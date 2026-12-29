<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use Illuminate\Database\Query\Builder;
use MohamedMoussaSoli\Accounting\Contracts\LedgerCheck;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\Models\Settlement;

/**
 * What parties owe, item by item, must be the balance of the control accounts.
 */
final readonly class OpenItemCheck implements LedgerCheck
{
    public function problems(Entity $entity): array
    {
        return [...$this->wrongItems($entity), ...$this->wrongTotals($entity)];
    }

    /**
     * @return list<string>
     */
    private function wrongItems(Entity $entity): array
    {
        $settled = [];

        foreach ([Side::Debit, Side::Credit] as $side) {
            $rows = Settlement::query()->active()->toBase()
                ->where('entity_id', $entity->id)
                ->groupBy("{$side->value}_item_id")
                ->select("{$side->value}_item_id as item")
                ->selectRaw($side === Side::Debit ? 'SUM(amount) as amount, SUM(debit_base) as base' : 'SUM(amount) as amount, SUM(credit_base) as base')
                ->get();

            foreach ($rows as $row) {
                $settled[(int) $row->item] = [(int) $row->amount, (int) $row->base];
            }
        }

        $problems = [];

        foreach (OpenItem::query()->where('entity_id', $entity->id)->lazyById(500) as $item) {
            [$amount, $base] = $settled[$item->id] ?? [0, 0];

            if ($item->open_amount !== $item->amount - $amount || $item->open_base !== $item->base_amount - $base) {
                $problems[] = "Open item {$item->id} does not match its settlements.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function wrongTotals(Entity $entity): array
    {
        $entries = (new JournalEntry)->getTable();
        $lines = (new JournalLine)->getTable();
        $accounts = (new Account)->getTable();

        $ledger = $this->totals(JournalLine::query()->toBase()
            ->join($entries, "{$entries}.id", '=', "{$lines}.entry_id")
            ->join($accounts, "{$accounts}.id", '=', "{$lines}.account_id")
            ->where("{$entries}.entity_id", $entity->id)
            ->where("{$entries}.status", EntryStatus::Posted->value)
            ->where("{$accounts}.is_control", true)
            ->groupBy('account_id', 'party_type', 'party_id', "{$lines}.currency")
            ->select('account_id', 'party_type', 'party_id', "{$lines}.currency")
            ->selectRaw('SUM(debit) as debit, SUM(credit) as credit, SUM(base_debit) as base_debit, SUM(base_credit) as base_credit'));

        $items = $this->totals(OpenItem::query()->toBase()
            ->where('entity_id', $entity->id)
            ->groupBy('account_id', 'party_type', 'party_id', 'currency')
            ->select('account_id', 'party_type', 'party_id', 'currency')
            ->selectRaw("SUM(CASE WHEN side = 'debit' THEN open_amount ELSE 0 END) as debit")
            ->selectRaw("SUM(CASE WHEN side = 'credit' THEN open_amount ELSE 0 END) as credit")
            ->selectRaw("SUM(CASE WHEN side = 'debit' THEN open_base ELSE 0 END) as base_debit")
            ->selectRaw("SUM(CASE WHEN side = 'credit' THEN open_base ELSE 0 END) as base_credit"));

        $problems = [];

        foreach ($ledger + $items as $key => $row) {
            if (($ledger[$key]['net'] ?? [0, 0]) !== ($items[$key]['net'] ?? [0, 0])) {
                $problems[] = "The open items of {$row['party']} on account {$row['account']} ({$row['currency']}) do not add up to its balance.";
            }
        }

        return $problems;
    }

    /**
     * @return array<string, array{account: int, party: string, currency: string, net: array{int, int}}>
     */
    private function totals(Builder $query): array
    {
        $totals = [];

        foreach ($query->get() as $row) {
            $totals["{$row->account_id}|{$row->party_type}|{$row->party_id}|{$row->currency}"] = [
                'account' => (int) $row->account_id,
                'party' => "{$row->party_type} #{$row->party_id}",
                'currency' => (string) $row->currency,
                'net' => [(int) $row->debit - (int) $row->credit, (int) $row->base_debit - (int) $row->base_credit],
            ];
        }

        return $totals;
    }
}
