<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\LedgerCheck;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\CurrencyRecord;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\NumberSequence;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountBalance;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;

/**
 * Proves the ledger from its lines alone, to catch changes made behind the
 * engine's back.
 */
final readonly class LedgerVerifier
{
    /**
     * @param  list<LedgerCheck>  $checks
     */
    public function __construct(private Entity $entity, private Sequences $sequences, private AuditLog $audit, private array $checks = []) {}

    /**
     * @return list<string> one message per problem, empty when all is well
     */
    public function problems(): array
    {
        return DB::transaction(function (): array {
            $this->sequences->lockLedger($this->entity);

            return [
                ...$this->changedCurrencies(),
                ...$this->unbalancedEntries(),
                ...$this->brokenSequences(),
                ...$this->wrongBalances(),
                ...$this->wrongShares(),
                ...array_merge(...array_map(fn (LedgerCheck $check): array => $check->problems($this->entity), $this->checks)),
            ];
        });
    }

    /**
     * Rewrites the stored balances from the lines.
     */
    public function rebuildBalances(): void
    {
        DB::transaction(function (): void {
            $this->sequences->lockLedger($this->entity);

            AccountBalance::query()->whereIn('period_id', $this->periodIds())->delete();

            foreach (array_chunk(array_values($this->expectedBalances()), 200) as $rows) {
                AccountBalance::query()->insert($rows);
            }

            $this->audit->record($this->entity->id, 'balances.rebuilt', $this->entity);
        });
    }

    /**
     * @return list<string>
     */
    private function changedCurrencies(): array
    {
        return array_values(CurrencyRecord::query()->orderBy('code')->get()
            ->filter(fn (CurrencyRecord $record): bool => Currency::of($record->code)->minorUnits !== $record->minor_units)
            ->map(fn (CurrencyRecord $record): string => "Currency {$record->code} was used with {$record->minor_units} decimals but is configured with ".Currency::of($record->code)->minorUnits.'.')
            ->all());
    }

    /**
     * @return list<string>
     */
    private function unbalancedEntries(): array
    {
        $entries = (new JournalEntry)->getTable();
        $lines = (new JournalLine)->getTable();

        return array_values(JournalEntry::query()
            ->toBase()
            ->leftJoin($lines, "{$lines}.entry_id", '=', "{$entries}.id")
            ->where("{$entries}.entity_id", $this->entity->id)
            ->where("{$entries}.status", EntryStatus::Posted->value)
            ->groupBy("{$entries}.id", "{$entries}.number", "{$entries}.total")
            ->select("{$entries}.number", "{$entries}.total")
            ->selectRaw('COALESCE(SUM(base_debit), 0) as debit, COALESCE(SUM(base_credit), 0) as credit')
            ->orderBy("{$entries}.id")
            ->get()
            ->filter(fn (object $row): bool => (string) $row->debit !== (string) $row->credit || (string) $row->debit !== (string) $row->total)
            ->map(fn (object $row): string => "Entry {$row->number} does not balance: total {$row->total}, debit {$row->debit}, credit {$row->credit}.")
            ->all());
    }

    /**
     * @return list<string>
     */
    private function brokenSequences(): array
    {
        $used = JournalEntry::query()
            ->toBase()
            ->where('entity_id', $this->entity->id)
            ->whereNotNull('sequence_key')
            ->groupBy('sequence_key')
            ->select('sequence_key')
            ->selectRaw('COUNT(*) as entries')
            ->pluck('entries', 'sequence_key');

        return array_values(NumberSequence::query()
            ->where('entity_id', $this->entity->id)
            ->where('key', 'like', 'entry%')
            ->orderBy('key')
            ->get()
            ->filter(fn (NumberSequence $sequence): bool => (int) $used->get($sequence->key, 0) !== $sequence->value)
            ->map(fn (NumberSequence $sequence): string => "Sequence {$sequence->key} reached {$sequence->value} but has {$used->get($sequence->key, 0)} entries.")
            ->all());
    }

    /**
     * @return list<string>
     */
    private function wrongBalances(): array
    {
        $expected = $this->expectedBalances();

        $stored = AccountBalance::query()
            ->whereIn('period_id', $this->periodIds())
            ->sharedLock()
            ->get()
            ->mapWithKeys(fn (AccountBalance $balance): array => [
                "{$balance->account_id}|{$balance->period_id}|{$balance->currency}" => $balance->only(
                    ['account_id', 'period_id', 'currency', 'debit', 'credit', 'base_debit', 'base_credit'],
                ),
            ])
            ->all();

        $problems = [];

        foreach ($expected + $stored as $key => $row) {
            // A period without lines may have no balance, or one of zero.
            $zero = ['debit' => 0, 'credit' => 0, 'base_debit' => 0, 'base_credit' => 0] + $row;

            if (($expected[$key] ?? $zero) != ($stored[$key] ?? $zero)) {
                $problems[] = "The stored balance of account {$row['account_id']} in period {$row['period_id']} ({$row['currency']}) does not match its lines.";
            }
        }

        return $problems;
    }

    /**
     * What a line gives to the values of one dimension must add up to the line.
     *
     * @return list<string>
     */
    private function wrongShares(): array
    {
        $entries = (new JournalEntry)->getTable();
        $lines = (new JournalLine)->getTable();
        $shares = (new LineDimension)->getTable();

        return array_values(LineDimension::query()
            ->toBase()
            ->join($lines, "{$lines}.id", '=', "{$shares}.line_id")
            ->join($entries, "{$entries}.id", '=', "{$lines}.entry_id")
            ->where("{$entries}.entity_id", $this->entity->id)
            ->groupBy("{$lines}.id", "{$shares}.dimension_id", "{$entries}.id", "{$lines}.line_no", 'debit', 'credit', 'base_debit', 'base_credit')
            ->select("{$entries}.id as entry", "{$lines}.line_no", 'debit', 'credit', 'base_debit', 'base_credit')
            ->selectRaw('SUM(amount) as amount, SUM(base_amount) as base_amount')
            ->orderBy("{$lines}.id")
            ->get()
            ->filter(fn (object $row): bool => (int) $row->amount !== $row->debit + $row->credit || (int) $row->base_amount !== $row->base_debit + $row->base_credit)
            ->map(fn (object $row): string => "Line {$row->line_no} of entry {$row->entry} is not fully split over its dimension.")
            ->all());
    }

    /**
     * @return array<string, array<string, int|string>>
     */
    private function expectedBalances(): array
    {
        $entries = (new JournalEntry)->getTable();
        $lines = (new JournalLine)->getTable();

        return JournalLine::query()
            ->toBase()
            ->join($entries, "{$entries}.id", '=', "{$lines}.entry_id")
            ->where("{$entries}.entity_id", $this->entity->id)
            ->where("{$entries}.status", EntryStatus::Posted->value)
            ->groupBy('account_id', 'period_id', 'currency')
            ->select('account_id', 'period_id', 'currency')
            ->selectRaw('SUM(debit) as debit, SUM(credit) as credit, SUM(base_debit) as base_debit, SUM(base_credit) as base_credit')
            ->get()
            ->mapWithKeys(fn (object $row): array => ["{$row->account_id}|{$row->period_id}|{$row->currency}" => [
                'account_id' => (int) $row->account_id,
                'period_id' => (int) $row->period_id,
                'currency' => (string) $row->currency,
                'debit' => (int) $row->debit,
                'credit' => (int) $row->credit,
                'base_debit' => (int) $row->base_debit,
                'base_credit' => (int) $row->base_credit,
            ]])
            ->all();
    }

    /**
     * @return list<int>
     */
    private function periodIds(): array
    {
        return array_values(Period::query()->where('entity_id', $this->entity->id)->pluck('id')->all());
    }
}
