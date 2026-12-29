<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use Brick\Math\BigInteger;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountBalance;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedLine;

/**
 * Keeps the running totals of a period. Only call it while holding the ledger
 * lock: it reads, adds and writes back, which also catches an overflow that
 * SQLite would silently turn into a float.
 */
final class BalanceUpdater
{
    private const array COLUMNS = ['debit', 'credit', 'base_debit', 'base_credit'];

    /**
     * @param  list<PreparedLine>  $lines
     */
    public function add(Period $period, array $lines): void
    {
        $rows = [];

        foreach ($lines as $line) {
            $row = $line->toRow(0, 0);
            $key = "{$row['account_id']}|{$row['currency']}";
            $rows[$key] ??= [
                'account_id' => $row['account_id'],
                'period_id' => $period->id,
                'currency' => $row['currency'],
            ] + array_fill_keys(self::COLUMNS, BigInteger::zero());

            foreach (self::COLUMNS as $column) {
                $rows[$key][$column] = $rows[$key][$column]->plus($row[$column]);
            }
        }

        ksort($rows);

        $this->createMissing($period, $rows);

        foreach ($rows as $row) {
            $balance = AccountBalance::query()
                ->where('account_id', $row['account_id'])
                ->where('period_id', $period->id)
                ->where('currency', $row['currency'])
                ->lockForUpdate()
                ->firstOrFail();

            foreach (self::COLUMNS as $column) {
                $balance->{$column} = Money::ofMinor($row[$column]->plus($balance->{$column}), $row['currency'])->minor;
            }

            $balance->save();
        }
    }

    /**
     * So that every locking read finds its row, see Sequences::lockLedger().
     *
     * @param  array<string, array<string, mixed>>  $rows
     */
    private function createMissing(Period $period, array $rows): void
    {
        $existing = AccountBalance::query()
            ->where('period_id', $period->id)
            ->whereIn('account_id', array_unique(array_column($rows, 'account_id')))
            ->get()
            ->keyBy(fn (AccountBalance $balance): string => "{$balance->account_id}|{$balance->currency}");

        $missing = array_diff_key($rows, $existing->all());

        if ($missing !== []) {
            AccountBalance::query()->insertOrIgnore(array_values(array_map(
                fn (array $row): array => array_replace($row, array_fill_keys(self::COLUMNS, 0)),
                $missing,
            )));
        }
    }
}
