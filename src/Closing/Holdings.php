<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerTotals;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Totals;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

/**
 * Balances in the detail that an entry over them needs.
 */
final readonly class Holdings
{
    public function __construct(private Entity $entity, private LedgerTotals $totals) {}

    /**
     * @param  Collection<int, Account>  $accounts
     * @return list<Holding> what they hold at the end of a day, by account code
     */
    public function until(CarbonImmutable $day, Collection $accounts): array
    {
        [$control, $plain] = $accounts->partition(fn (Account $account): bool => $account->is_control);
        $holdings = $this->byParty($day, $control->keyBy('id'));
        $totals = $this->totals->until($day, array_values($plain->pluck('id')->all()));

        foreach ($plain as $account) {
            foreach ($totals[$account->id] ?? [] as $currency => $sum) {
                $holdings[] = new Holding($account, Currency::of($currency), $sum);
            }
        }

        usort($holdings, fn (Holding $a, Holding $b): int => [$a->account->code, $a->currency->code, $a->partyType, $a->partyId] <=> [$b->account->code, $b->currency->code, $b->partyType, $b->partyId]);

        return $holdings;
    }

    /**
     * @param  Collection<int, Account>  $accounts  by id
     * @return list<Holding>
     */
    private function byParty(CarbonImmutable $day, Collection $accounts): array
    {
        $entries = JournalEntry::query()->posted()->where('entity_id', $this->entity->id)->where('entry_date', '<=', $day->format('Y-m-d'));

        return array_values(JournalLine::query()->toBase()
            ->whereIn('entry_id', $entries->select('id'))
            ->whereIn('account_id', $accounts->keys())
            ->groupBy('account_id', 'currency', 'party_type', 'party_id')
            ->select('account_id', 'currency', 'party_type', 'party_id')
            ->selectRaw('SUM(debit) as debit, SUM(credit) as credit, SUM(base_debit) as base_debit, SUM(base_credit) as base_credit')
            ->get()
            ->map(fn (object $row): Holding => new Holding(
                $accounts->firstOrFail('id', (int) $row->account_id),
                Currency::of($row->currency),
                new Totals(
                    BigInteger::of((string) $row->debit),
                    BigInteger::of((string) $row->credit),
                    BigInteger::of((string) $row->base_debit),
                    BigInteger::of((string) $row->base_credit),
                ),
                $row->party_type,
                $row->party_id,
            ))
            ->all());
    }
}
