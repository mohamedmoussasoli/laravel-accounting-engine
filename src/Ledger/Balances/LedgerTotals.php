<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountBalance;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;

/**
 * Sums everything posted up to a day. Whole periods come from the stored
 * balances; only the period the day falls inside is added up from its lines.
 */
final readonly class LedgerTotals
{
    public function __construct(private Entity $entity) {}

    /**
     * @param  CarbonImmutable|null  $until  the last day included, or null for everything
     * @param  list<int>|null  $accountIds
     * @return array<int, array<string, Totals>> by account id, then currency
     */
    public function until(?CarbonImmutable $until, ?array $accountIds = null, bool $includeAdjusting = true): array
    {
        $day = $until?->format('Y-m-d');

        $wholePeriods = $this->periods($includeAdjusting)->when($day, fn (Builder $query) => $query->where('ends_on', '<=', $day));

        $totals = $this->collect([], AccountBalance::query()->toBase()->whereIn('period_id', $wholePeriods->select('id')), $accountIds);

        if ($day === null) {
            return $totals;
        }

        $openPeriod = $this->periods($includeAdjusting)->where('starts_on', '<=', $day)->where('ends_on', '>', $day);

        $entries = JournalEntry::query()
            ->where('entity_id', $this->entity->id)
            ->where('status', EntryStatus::Posted)
            ->where('entry_date', '<=', $day)
            ->whereIn('period_id', $openPeriod->select('id'));

        return $this->collect($totals, JournalLine::query()->toBase()->whereIn('entry_id', $entries->select('id')), $accountIds);
    }

    /**
     * What closing entries took out of the accounts between two days, less what
     * reopening a year put back.
     *
     * @return array<int, array<string, Totals>> by account id, then currency
     */
    public function closings(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $entries = JournalEntry::query()
            ->posted()
            ->where('entity_id', $this->entity->id)
            ->where('entry_date', '<=', $to->format('Y-m-d'))
            ->when($from, fn (Builder $query) => $query->where('entry_date', '>=', $from?->format('Y-m-d')))
            ->where(fn (Builder $query) => $query
                ->where('type', EntryType::Closing)
                ->orWhereIn('reversal_of_id', JournalEntry::query()->where('entity_id', $this->entity->id)->where('type', EntryType::Closing)->select('id')));

        return $this->collect([], JournalLine::query()->toBase()->whereIn('entry_id', $entries->select('id')), null);
    }

    /**
     * Everything posted to an account in one currency, even what the host's
     * transaction is too old to see. Only call it while holding the ledger lock,
     * and only for an account with a few open periods.
     */
    public function current(int $accountId, string $currency): Totals
    {
        $balances = AccountBalance::query()->where('account_id', $accountId)->where('currency', $currency);
        // The balances of a closed period do not change any more.
        $open = $this->periods(true)->where('status', '!=', PeriodStatus::Closed)->orderBy('id')->pluck('id');
        $known = (clone $balances)->pluck('period_id');
        $zeros = array_fill_keys(['debit', 'credit', 'base_debit', 'base_credit'], 0);

        // So that every locking read finds its row, see Sequences::lockLedger().
        AccountBalance::query()->insertOrIgnore($open->diff($known)->map(
            fn (int $periodId): array => ['account_id' => $accountId, 'period_id' => $periodId, 'currency' => $currency] + $zeros,
        )->values()->all());

        $rows = (clone $balances)->whereNotIn('period_id', $open)->get()
            ->concat($open->map(fn (int $periodId): AccountBalance => (clone $balances)->where('period_id', $periodId)->lockForUpdate()->firstOrFail()));

        return $rows->reduce(
            fn (Totals $sum, AccountBalance $row): Totals => $sum->plus(new Totals(
                BigInteger::of($row->debit),
                BigInteger::of($row->credit),
                BigInteger::of($row->base_debit),
                BigInteger::of($row->base_credit),
            )),
            Totals::zero(),
        );
    }

    /**
     * @return Builder<Period>
     */
    private function periods(bool $includeAdjusting): Builder
    {
        return Period::query()
            ->where('entity_id', $this->entity->id)
            ->when(! $includeAdjusting, fn (Builder $query) => $query->where('is_adjusting', false));
    }

    /**
     * @param  array<int, array<string, Totals>>  $totals
     * @param  list<int>|null  $accountIds
     * @return array<int, array<string, Totals>>
     */
    private function collect(array $totals, QueryBuilder $query, ?array $accountIds): array
    {
        $rows = $query
            ->when($accountIds !== null, fn (QueryBuilder $query) => $query->whereIn('account_id', $accountIds ?? []))
            ->groupBy('account_id', 'currency')
            ->select('account_id', 'currency')
            ->selectRaw('SUM(debit) as debit, SUM(credit) as credit, SUM(base_debit) as base_debit, SUM(base_credit) as base_credit')
            ->get();

        foreach ($rows as $row) {
            $current = $totals[(int) $row->account_id][$row->currency] ?? Totals::zero();

            $totals[(int) $row->account_id][$row->currency] = $current->plus(new Totals(
                BigInteger::of((string) $row->debit),
                BigInteger::of((string) $row->credit),
                BigInteger::of((string) $row->base_debit),
                BigInteger::of((string) $row->base_credit),
            ));
        }

        return $totals;
    }
}
