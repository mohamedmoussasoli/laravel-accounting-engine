<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReportLayout;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\Models\Settlement;

/**
 * What customers owe and what suppliers are owed.
 */
final readonly class PartyReports
{
    private const array RECEIVABLES = ['accounts_receivable', 'customer_advances'];

    private const array PAYABLES = ['accounts_payable', 'supplier_advances'];

    public function __construct(private Entity $entity, private AccountRoles $roles) {}

    /**
     * @param  Currency|string|null  $currency  only what is in this currency, shown in it; everything in the base currency when null
     * @param  list<int>  $days  where each bucket of overdue days ends
     */
    public function receivablesAging(DateTimeInterface|string $asOf, Currency|string|null $currency = null, array $days = [30, 60, 90]): Aging
    {
        return $this->aging(self::RECEIVABLES, Side::Debit, $asOf, $currency, $days);
    }

    /**
     * @param  list<int>  $days
     */
    public function payablesAging(DateTimeInterface|string $asOf, Currency|string|null $currency = null, array $days = [30, 60, 90]): Aging
    {
        return $this->aging(self::PAYABLES, Side::Credit, $asOf, $currency, $days);
    }

    /**
     * Everything between you and one party, as a customer and as a supplier.
     *
     * @param  Currency|string|null  $currency  only what is in this currency, shown in it; everything in the base currency when null
     */
    public function statement(
        Model $party,
        DateTimeInterface|string|null $from,
        DateTimeInterface|string $to,
        Currency|string|null $currency = null,
    ): PartyStatement {
        $from = $from === null ? null : LedgerDate::parse($from);
        $to = LedgerDate::parse($to);

        if ($from !== null && $from->isAfter($to)) {
            throw new InvalidDate('A report cannot start after it ends.', ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
        }

        $currency = $currency === null ? null : Currency::of($currency);
        $shown = $currency ?? $this->entity->baseCurrency();
        $prefix = $currency === null ? 'base_' : '';
        $entries = (new JournalEntry)->getTable();
        $opening = Money::zero($shown);

        if ($from !== null) {
            $sum = $this->lines($party, $currency)->toBase()->where("{$entries}.entry_date", '<', $from->format('Y-m-d'))
                ->selectRaw($currency === null ? 'SUM(base_debit) as debit, SUM(base_credit) as credit' : 'SUM(debit) as debit, SUM(credit) as credit')
                ->first();

            $opening = Money::ofMinor((string) ($sum->debit ?? '0'), $shown)->minus(Money::ofMinor((string) ($sum->credit ?? '0'), $shown));
        }

        $lines = $this->lines($party, $currency)
            ->with('entry')
            ->select((new JournalLine)->getTable().'.*')
            ->where("{$entries}.entry_date", '<=', $to->format('Y-m-d'))
            ->when($from, fn (Builder $query) => $query->where("{$entries}.entry_date", '>=', $from?->format('Y-m-d')))
            ->orderBy("{$entries}.entry_date")
            ->orderBy("{$entries}.posting_order")
            ->orderBy('line_no')
            ->get();

        $balance = $opening;
        $rows = [];

        foreach ($lines as $line) {
            [$debit, $credit] = [Money::ofMinor($line->{"{$prefix}debit"}, $shown), Money::ofMinor($line->{"{$prefix}credit"}, $shown)];
            $balance = $balance->plus($debit)->minus($credit);

            // A correction of the base value moves nothing in its own currency.
            if (! $debit->isZero() || ! $credit->isZero()) {
                $rows[] = new StatementLine($line, $debit, $credit, $balance);
            }
        }

        return new PartyStatement(Party::of($party), $from, $to, $opening, $balance, $rows);
    }

    /**
     * @param  list<string>  $roles
     * @param  list<int>  $days
     */
    private function aging(array $roles, Side $side, DateTimeInterface|string $asOf, Currency|string|null $currency, array $days): Aging
    {
        $asOf = LedgerDate::parse($asOf);
        $currency = $currency === null ? null : Currency::of($currency);
        $shown = $currency ?? $this->entity->baseCurrency();

        if ($days === [] || min($days) < 1 || $days !== array_values(array_unique($days)) || $days !== $this->sorted($days)) {
            throw new InvalidReportLayout('The days of an aging report must rise from one day up.');
        }

        $zero = Money::zero($shown);
        $rows = [];

        foreach ($this->itemsAsOf($roles, $asOf, $currency) as [$item, $minor]) {
            $party = new Party($item->party_type, $item->party_id);
            $key = "{$party->type}|{$party->id}";
            $bucket = $item->side === $side ? $this->bucket((int) $item->due_on->diffInDays($asOf), $days) : null;

            $rows[$key] = ($rows[$key] ?? new AgingRow($party, array_fill(0, count($days) + 2, $zero), $zero))->add($bucket, Money::ofMinor($minor, $shown));
        }

        ksort($rows, SORT_NATURAL);

        return new Aging($shown, $asOf, $days, array_values($rows));
    }

    /**
     * What was still open at the end of a day, whatever happened since.
     *
     * @param  list<string>  $roles
     * @return iterable<array{OpenItem, int}>
     */
    private function itemsAsOf(array $roles, CarbonImmutable $asOf, ?Currency $currency): iterable
    {
        $day = $asOf->format('Y-m-d');
        $accounts = array_values(array_unique(array_merge(...array_map($this->roles->accounts(...), $roles))));

        $items = OpenItem::query()
            ->where('entity_id', $this->entity->id)
            ->whereIn('account_id', $accounts)
            ->where('posted_on', '<=', $day)
            ->when($currency, fn (Builder $query) => $query->where('currency', $currency?->code));

        $settled = [];

        foreach ([Side::Debit, Side::Credit] as $side) {
            $rows = Settlement::query()->toBase()
                ->whereIn("{$side->value}_item_id", (clone $items)->select('id'))
                ->where('settled_on', '<=', $day)
                ->where(fn ($query) => $query->whereNull('undone_on')->orWhere('undone_on', '>', $day))
                ->groupBy("{$side->value}_item_id")
                ->select("{$side->value}_item_id as item")
                ->selectRaw(match (true) {
                    $currency !== null => 'SUM(amount) as settled',
                    $side === Side::Debit => 'SUM(debit_base) as settled',
                    default => 'SUM(credit_base) as settled',
                })
                ->pluck('settled', 'item');

            foreach ($rows as $item => $amount) {
                $settled[$item] = (int) $amount;
            }
        }

        foreach ($items->lazyById(500) as $item) {
            $open = ($currency === null ? $item->base_amount : $item->amount) - ($settled[$item->id] ?? 0);

            if ($open !== 0) {
                yield [$item, $open];
            }
        }
    }

    /**
     * @param  list<int>  $days
     */
    private function bucket(int $overdue, array $days): int
    {
        foreach ([0, ...$days] as $index => $day) {
            if ($overdue <= $day) {
                return $index;
            }
        }

        return count($days) + 1;
    }

    /**
     * @param  list<int>  $days
     * @return list<int>
     */
    private function sorted(array $days): array
    {
        sort($days);

        return $days;
    }

    /**
     * @return Builder<JournalLine>
     */
    private function lines(Model $party, ?Currency $currency): Builder
    {
        $lines = (new JournalLine)->getTable();
        $entries = (new JournalEntry)->getTable();
        $accounts = array_merge(...array_map($this->roles->accounts(...), [...self::RECEIVABLES, ...self::PAYABLES]));

        return JournalLine::query()
            ->join($entries, "{$entries}.id", '=', "{$lines}.entry_id")
            ->where("{$entries}.entity_id", $this->entity->id)
            ->where("{$entries}.status", EntryStatus::Posted)
            ->where('party_type', $party->getMorphClass())
            ->where('party_id', (string) $party->getKey())
            ->whereIn('account_id', array_values(array_unique($accounts)))
            ->when($currency, fn (Builder $query) => $query->where("{$lines}.currency", $currency?->code));
    }
}
