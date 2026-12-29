<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Banking;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\ReconciledLine;
use MohamedMoussaSoli\Accounting\Finance\Models\Reconciliation;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

/**
 * What the books say happened on a bank account.
 */
final readonly class BookLines
{
    /**
     * Lines that no statement has confirmed, oldest first.
     *
     * @return Collection<int, JournalLine> by id
     */
    public function unconfirmed(MoneyAccount $account): Collection
    {
        return $this->get($this->lines($account)->whereNotIn('id', ReconciledLine::query()->select('line_id')));
    }

    /**
     * Lines dated until the end of a statement that neither it nor an earlier
     * one confirmed, although a later one may have.
     *
     * @return Collection<int, JournalLine> by id
     */
    public function outstanding(BankStatement $statement): Collection
    {
        return $this->get($this->lines($statement->moneyAccount)
            ->whereNotIn('id', $this->confirmedUntil($statement))
            ->whereIn('entry_id', $this->entries()->where('entry_date', '<=', $statement->ends_on->format('Y-m-d'))->select('id')));
    }

    /**
     * Lines the bank confirmed by the end of a statement, but that the books
     * have on a later day.
     *
     * @return Collection<int, JournalLine> by id
     */
    public function early(BankStatement $statement): Collection
    {
        return $this->get($this->lines($statement->moneyAccount)
            ->whereIn('id', $this->confirmedUntil($statement))
            ->whereIn('entry_id', $this->entries()->where('entry_date', '>', $statement->ends_on->format('Y-m-d'))->select('id')));
    }

    /**
     * Above zero for money in, as on a statement.
     */
    public static function signed(JournalLine $line): Money
    {
        return Money::ofMinor($line->debit - $line->credit, $line->currency);
    }

    /**
     * @param  iterable<JournalLine>  $lines
     */
    public static function sum(iterable $lines, MoneyAccount $account): Money
    {
        $sum = Money::zero($account->currency);

        foreach ($lines as $line) {
            $sum = $sum->plus(self::signed($line));
        }

        return $sum;
    }

    /**
     * Lines without an amount only move the base value, which no bank sees.
     *
     * @return Builder<JournalLine>
     */
    private function lines(MoneyAccount $account): Builder
    {
        return JournalLine::query()
            ->where('account_id', $account->account_id)
            ->whereColumn('debit', '!=', 'credit')
            ->whereIn('entry_id', $this->entries()->select('id'));
    }

    /**
     * @return Builder<JournalEntry>
     */
    private function entries(): Builder
    {
        return JournalEntry::query()->posted();
    }

    /**
     * @return Builder<ReconciledLine>
     */
    private function confirmedUntil(BankStatement $statement): Builder
    {
        $statements = BankStatement::query()
            ->where('money_account_id', $statement->money_account_id)
            ->where('ends_on', '<=', $statement->ends_on->format('Y-m-d'));

        return ReconciledLine::query()
            ->whereIn('reconciliation_id', Reconciliation::query()->whereIn('statement_id', $statements->select('id'))->select('id'))
            ->select('line_id');
    }

    /**
     * @param  Builder<JournalLine>  $query
     * @return Collection<int, JournalLine>
     */
    private function get(Builder $query): Collection
    {
        return $query->with('entry')->get()
            ->sortBy(fn (JournalLine $line): array => [$line->entry->entry_date->format('Y-m-d'), $line->id])
            ->keyBy('id')
            ->toBase();
    }
}
