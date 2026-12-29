<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Banking;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReconciliation;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatementLine;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\ReconciledLine;
use MohamedMoussaSoli\Accounting\Finance\Models\Reconciliation;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Compares the statements of a bank with the books. Statements of an account
 * follow each other: each one opens with what the one before it closed with.
 */
final readonly class BankReconciliation
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private MoneyAccounts $accounts,
        private BookLines $books,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
        private ActorResolver $actors,
    ) {}

    /**
     * Stores a statement. The first one of an account also confirms the
     * entries from before it, if they add up to its opening balance.
     *
     * @param  MoneyAccount|Account|string  $account  or the name of an account role
     * @param  list<StatementRow>  $rows  see StatementCsv to read them from a file
     */
    public function import(
        MoneyAccount|Account|string $account,
        DateTimeInterface|string $from,
        DateTimeInterface|string $to,
        Money $opening,
        Money $closing,
        array $rows,
        ?string $reference = null,
    ): BankStatement {
        return DB::transaction(function () use ($account, $from, $to, $opening, $closing, $rows, $reference): BankStatement {
            $this->sequences->lockLedger($this->entity);
            $this->features->ensure('bank_reconciliation');
            $account = $this->accounts->get($account);

            $statement = new BankStatement([
                'entity_id' => $this->entity->id,
                'money_account_id' => $account->id,
                'reference' => $reference,
                'starts_on' => LedgerDate::parse($from),
                'ends_on' => LedgerDate::parse($to),
                'opening_balance' => $opening->minor,
                'closing_balance' => $closing->minor,
            ]);

            $this->assertAddsUp($statement, $account, $opening, $closing, $rows);
            $previous = $this->newest($account);
            $this->assertFollows($statement, $previous, $account);
            $statement->save();

            foreach (array_chunk($rows, 100, true) as $chunk) {
                BankStatementLine::query()->insert(array_map(fn (StatementRow $row, int $index): array => [
                    'statement_id' => $statement->id,
                    'position' => $index + 1,
                    'booked_on' => $row->date->format('Y-m-d'),
                    'amount' => $row->amount->minor,
                    'description' => $row->description,
                    'reference' => $row->reference,
                ], $chunk, array_keys($chunk)));
            }

            $this->audit->record($this->entity->id, 'statement.imported', $statement, ['account' => $account->account->code, 'to' => $statement->ends_on->format('Y-m-d'), 'closing' => (string) $closing]);

            if ($previous === null) {
                $lines = $this->before($statement);

                if ($lines->isNotEmpty() && BookLines::sum($lines, $account)->equals($opening)) {
                    $this->confirm($statement, ReconciliationKind::Opening, [], $lines);
                }
            }

            return $statement;
        });
    }

    /**
     * Says which entries from before the first statement its opening balance
     * covers: all of them but the ones that were still on their way.
     *
     * @param  list<JournalLine|JournalEntry>  $except
     */
    public function matchOpening(BankStatement $statement, array $except = []): Reconciliation
    {
        return $this->work($statement, function (BankStatement $statement) use ($except): Reconciliation {
            $isFirst = BankStatement::query()->where('money_account_id', $statement->money_account_id)->where('ends_on', '<', $statement->ends_on->format('Y-m-d'))->doesntExist();

            if (! $isFirst || $statement->reconciliations()->where('kind', ReconciliationKind::Opening)->exists()) {
                throw new InvalidReconciliation('Only the opening balance of the first statement is matched, and only once.', ['statement' => $statement->id]);
            }

            $skipped = array_map(fn (JournalLine $line): int => $line->id, $this->booked($statement, $except));
            $lines = $this->before($statement)->except($skipped);
            $this->assertEqual($statement->openingMoney(), BookLines::sum($lines, $statement->moneyAccount));

            return $this->confirm($statement, ReconciliationKind::Opening, [], $lines);
        });
    }

    /**
     * Matches whatever leaves no doubt: the same amount with the same
     * reference, or else the same amount within some days, when there is only
     * one candidate on each side. An entry and its reversal cancel each other.
     *
     * @param  int|null  $days  how far apart the bank and the books may be, or null for the config
     * @return list<Reconciliation>
     */
    public function autoMatch(BankStatement $statement, ?int $days = null): array
    {
        $days ??= (int) config('accounting.finance.reconciliation.days');

        return $this->work($statement, function (BankStatement $statement) use ($days): array {
            $books = $this->books->unconfirmed($statement->moneyAccount);
            $lines = $statement->lines->whereNull('reconciliation_id')->keyBy('id')->toBase();
            $matched = [];

            $normal = fn (?string $reference): string => mb_strtolower(trim($reference ?? ''));
            $passes = [
                fn (BankStatementLine $line, JournalLine $book): bool => $normal($line->reference) !== '' && $normal($line->reference) === $normal($book->reference),
                fn (BankStatementLine $line, JournalLine $book): bool => $line->booked_on->diffInDays($book->entry->entry_date, true) <= $days,
            ];

            foreach ($passes as $fits) {
                foreach ($this->certain($lines, $books, $fits) as $lineId => $bookId) {
                    $matched[] = $this->confirm($statement, ReconciliationKind::Automatic, $lines->only([$lineId]), $books->only([$bookId]));
                    $lines->forget($lineId);
                    $books->forget($bookId);
                }
            }

            $end = $statement->ends_on;
            $books = $books->filter(fn (JournalLine $book): bool => $book->entry->entry_date->lessThanOrEqualTo($end));

            foreach ($books as $book) {
                $original = $books->first(fn (JournalLine $other): bool => $other->entry_id === $book->entry->reversal_of_id && $other->line_no === $book->line_no);

                if ($original !== null) {
                    $matched[] = $this->confirm($statement, ReconciliationKind::Offset, [], [$original, $book]);
                }
            }

            return $matched;
        });
    }

    /**
     * Matches by hand. Any number of lines on both sides, as long as they add
     * up to the same amount.
     *
     * @param  BankStatementLine|list<BankStatementLine>  $lines
     * @param  JournalLine|JournalEntry|list<JournalLine|JournalEntry>  $books  an entry stands for its lines on the account
     */
    public function match(BankStatement $statement, BankStatementLine|array $lines, JournalLine|JournalEntry|array $books): Reconciliation
    {
        return $this->work($statement, function (BankStatement $statement) use ($lines, $books): Reconciliation {
            $lines = (new Collection(is_array($lines) ? $lines : [$lines]))->map(fn (BankStatementLine $line): BankStatementLine => $this->unmatched($statement, $line))->keyBy('id')->all();
            $books = $this->booked($statement, is_array($books) ? $books : [$books]);

            if ($lines === [] && $books === []) {
                throw new InvalidReconciliation('There is nothing to match.');
            }

            $sum = array_reduce($lines, fn (Money $sum, BankStatementLine $line): Money => $sum->plus($line->money()), Money::zero($statement->moneyAccount->currency));
            $this->assertEqual($sum, BookLines::sum($books, $statement->moneyAccount));

            return $this->confirm($statement, ReconciliationKind::Manual, $lines, $books);
        });
    }

    public function unmatch(Reconciliation $reconciliation): void
    {
        $this->work($reconciliation->statement, function (BankStatement $statement) use ($reconciliation): bool {
            $reconciliation = $statement->reconciliations()->whereKey($reconciliation->id)->first()
                ?? throw new InvalidReconciliation('The match was already undone.', ['reconciliation' => $reconciliation->id]);

            $this->audit->record($this->entity->id, 'statement.unmatched', $statement, ['reconciliation' => $reconciliation->id, 'kind' => $reconciliation->kind->value]);

            return $this->forget($reconciliation);
        });
    }

    /**
     * Posts what only the bank knew, such as a charge or interest, and matches
     * it.
     *
     * @param  Account|string  $account  what it was for: an account, or the name of an account role
     * @param  Model|null  $party  whose account it is, when the account needs one
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @param  DateTimeInterface|string|null  $on  another day than the bank's, such as when the period is closed
     */
    public function record(
        BankStatementLine $line,
        Account|string $account,
        ?Model $party = null,
        array $dimensions = [],
        ExchangeRate|string|null $rate = null,
        DateTimeInterface|string|null $on = null,
        ?string $memo = null,
    ): JournalEntry {
        return $this->work($line->statement, function (BankStatement $statement) use ($line, $account, $party, $dimensions, $rate, $on, $memo): JournalEntry {
            $line = $this->unmatched($statement, $line);
            [$bankSide, $otherSide] = $line->amount > 0 ? ['debit', 'credit'] : ['credit', 'debit'];
            $amount = $line->money()->abs();

            $entry = (new JournalBuilder($this->ledger, (string) config('accounting.finance.journals.treasury')))
                ->on($on ?? $line->booked_on)
                ->memo($memo ?? $line->description ?? 'Bank statement')
                ->source($statement)
                ->allowControlAccounts()
                ->{$bankSide}($statement->moneyAccount->account, $amount, rate: $rate, reference: $line->reference)
                ->{$otherSide}($account, $amount, $party, rate: $rate, dimensions: $dimensions, reference: $line->reference)
                ->post();

            $this->confirm($statement, ReconciliationKind::Recorded, [$line], $entry->lines->where('line_no', 1));

            return $entry;
        });
    }

    /**
     * How the bank and the books differ, and why.
     */
    public function report(BankStatement $statement): ReconciliationReport
    {
        $this->assertOwn($statement);
        $account = $statement->moneyAccount;
        [$outstanding, $early] = [$this->books->outstanding($statement), $this->books->early($statement)];

        $unrecorded = BankStatementLine::query()
            ->whereNull('reconciliation_id')
            ->whereIn('statement_id', BankStatement::query()->where('money_account_id', $account->id)->where('ends_on', '<=', $statement->ends_on->format('Y-m-d'))->select('id'))
            ->with('statement.moneyAccount')
            ->orderBy('booked_on')
            ->orderBy('id')
            ->get()
            ->all();

        $books = $this->accounts->balance($account, $statement->ends_on);
        $explained = $books->minus(BookLines::sum($outstanding, $account))->plus(BookLines::sum($early, $account));

        foreach ($unrecorded as $line) {
            $explained = $explained->plus($line->money());
        }

        return new ReconciliationReport(
            $statement,
            $statement->closingMoney(),
            $books,
            array_values($outstanding->all()),
            array_values($early->all()),
            array_values($unrecorded),
            $statement->closingMoney()->minus($explained),
        );
    }

    /**
     * Closes a statement when nothing on it is left to explain.
     */
    public function complete(BankStatement $statement): BankStatement
    {
        return $this->work($statement, function (BankStatement $statement): BankStatement {
            $hasEarlier = BankStatement::query()->incomplete()->where('money_account_id', $statement->money_account_id)
                ->where('ends_on', '<', $statement->ends_on->format('Y-m-d'))
                ->exists();

            if ($hasEarlier) {
                throw new InvalidReconciliation('An earlier statement is not complete. Complete that one first.', ['statement' => $statement->id]);
            }

            $report = $this->report($statement);

            if (! $report->isReconciled()) {
                throw new InvalidReconciliation(
                    'The statement is not reconciled: '.count($report->unrecorded)." of its lines are not matched, and {$report->difference} is not explained.",
                    ['statement' => $statement->id, 'unmatched' => count($report->unrecorded), 'difference' => (string) $report->difference],
                );
            }

            return $this->finish($statement, true);
        });
    }

    /**
     * Allows changes to a completed statement again, the newest one first.
     */
    public function reopen(BankStatement $statement): BankStatement
    {
        return $this->work($statement, function (BankStatement $statement): BankStatement {
            $hasLater = BankStatement::query()->where('money_account_id', $statement->money_account_id)
                ->where('ends_on', '>', $statement->ends_on->format('Y-m-d'))
                ->whereNotNull('completed_on')
                ->exists();

            if ($hasLater) {
                throw new InvalidReconciliation('A later statement is complete. Reopen that one first.', ['statement' => $statement->id]);
            }

            return $this->finish($statement, false);
        }, isComplete: true);
    }

    /**
     * Removes the newest statement, such as when the wrong file was imported.
     * Entries that were posted from it stay in the books.
     */
    public function discard(BankStatement $statement): void
    {
        $this->work($statement, function (BankStatement $statement): bool {
            if (! $statement->is($this->newest($statement->moneyAccount))) {
                throw new InvalidStatement('Only the newest statement can be removed.', ['statement' => $statement->id]);
            }

            $statement->reconciliations->each($this->forget(...));
            $statement->lines()->delete();
            $statement->delete();
            $this->audit->record($this->entity->id, 'statement.discarded', $statement, ['to' => $statement->ends_on->format('Y-m-d')]);

            return true;
        });
    }

    /**
     * Pairs that have no other candidate on either side.
     *
     * @param  Collection<int, BankStatementLine>  $lines
     * @param  Collection<int, JournalLine>  $books
     * @param  Closure(BankStatementLine, JournalLine): bool  $fits
     * @return array<int, int> the id of a journal line by the id of a statement line
     */
    private function certain(Collection $lines, Collection $books, Closure $fits): array
    {
        $byAmount = $books->groupBy(fn (JournalLine $book): int => BookLines::signed($book)->minor);
        $candidates = [];
        $wanted = [];

        foreach ($lines as $line) {
            foreach ($byAmount->get($line->amount) ?? [] as $book) {
                if ($fits($line, $book)) {
                    $candidates[$line->id][] = $book->id;
                    $wanted[$book->id] = ($wanted[$book->id] ?? 0) + 1;
                }
            }
        }

        $single = array_filter($candidates, fn (array $ids): bool => count($ids) === 1 && $wanted[$ids[0]] === 1);

        return array_map(fn (array $ids): int => $ids[0], $single);
    }

    /**
     * @param  iterable<BankStatementLine>  $lines
     * @param  iterable<JournalLine>  $books
     */
    private function confirm(BankStatement $statement, ReconciliationKind $kind, iterable $lines, iterable $books): Reconciliation
    {
        $reconciliation = Reconciliation::query()->create(['statement_id' => $statement->id, 'kind' => $kind, 'created_by' => $this->actors->actorId()]);

        foreach ($lines as $line) {
            $line->update(['reconciliation_id' => $reconciliation->id]);
        }

        foreach ($books as $book) {
            ReconciledLine::query()->create(['reconciliation_id' => $reconciliation->id, 'line_id' => $book->id]);
        }

        $this->audit->record($this->entity->id, 'statement.matched', $statement, ['reconciliation' => $reconciliation->id, 'kind' => $kind->value]);

        return $reconciliation;
    }

    private function forget(Reconciliation $reconciliation): bool
    {
        BankStatementLine::query()->where('reconciliation_id', $reconciliation->id)->update(['reconciliation_id' => null]);
        ReconciledLine::query()->where('reconciliation_id', $reconciliation->id)->delete();

        return (bool) $reconciliation->delete();
    }

    private function finish(BankStatement $statement, bool $isComplete): BankStatement
    {
        $statement->update(['completed_on' => $isComplete ? LedgerDate::today() : null]);
        $this->audit->record($this->entity->id, $isComplete ? 'statement.completed' : 'statement.reopened', $statement, ['to' => $statement->ends_on->format('Y-m-d')]);

        return $statement;
    }

    /**
     * Entries from before a statement, with the opening entry of the books even
     * when it has the same date.
     *
     * @return Collection<int, JournalLine>
     */
    private function before(BankStatement $statement): Collection
    {
        return $this->books->unconfirmed($statement->moneyAccount)->filter(fn (JournalLine $line): bool => $line->entry->entry_date->isBefore($statement->starts_on)
            || ($line->entry->type === EntryType::Opening && $line->entry->entry_date->lessThanOrEqualTo($statement->ends_on)));
    }

    private function newest(MoneyAccount $account): ?BankStatement
    {
        return BankStatement::query()->where('money_account_id', $account->id)->orderByDesc('ends_on')->lockForUpdate()->first();
    }

    private function unmatched(BankStatement $statement, BankStatementLine $line): BankStatementLine
    {
        $line = $statement->lines->firstWhere('id', $line->id) ?? throw new InvalidReconciliation('The line belongs to another statement.', ['line' => $line->id]);

        return $line->reconciliation_id === null ? $line : throw new InvalidReconciliation("Line {$line->position} of the statement is already matched.", ['line' => $line->id]);
    }

    /**
     * @param  list<JournalLine|JournalEntry>  $given
     * @return list<JournalLine>
     */
    private function booked(BankStatement $statement, array $given): array
    {
        $open = $given === [] ? new Collection : $this->books->unconfirmed($statement->moneyAccount);
        $found = [];

        foreach ($given as $book) {
            $lines = $book instanceof JournalEntry ? $open->where('entry_id', $book->id) : $open->where('id', $book->id);

            if ($lines->isEmpty()) {
                throw new InvalidReconciliation('An entry is not on this account, or is already matched.', ['key' => $book->id]);
            }

            foreach ($lines as $line) {
                $found[$line->id] = $line;
            }
        }

        return array_values($found);
    }

    private function assertEqual(Money $bank, Money $books): void
    {
        if (! $bank->equals($books)) {
            throw new InvalidReconciliation("The bank has {$bank} and the books have {$books}.", ['bank' => (string) $bank, 'books' => (string) $books]);
        }
    }

    /**
     * @param  list<StatementRow>  $rows
     */
    private function assertAddsUp(BankStatement $statement, MoneyAccount $account, Money $opening, Money $closing, array $rows): void
    {
        if (! $account->isBank()) {
            throw new InvalidStatement("Account [{$account->account->code}] is a cash box, which has no statements.", ['account' => $account->account->code]);
        }

        if ($statement->ends_on->isBefore($statement->starts_on)) {
            throw new InvalidStatement('The statement ends before it starts.');
        }

        foreach ([$opening, $closing, ...array_map(fn (StatementRow $row): Money => $row->amount, $rows)] as $money) {
            if (! $money->currency->is($account->holds())) {
                throw new CurrencyMismatch("The statement must be in {$account->currency}, not {$money->currency->code}.", ['expected' => $account->currency, 'actual' => $money->currency->code]);
            }
        }

        $sum = $opening;

        foreach ($rows as $index => $row) {
            $line = $index + 1;

            if ($row->amount->isZero() || $row->date->isBefore($statement->starts_on) || $row->date->isAfter($statement->ends_on)) {
                throw new InvalidStatement("Line {$line} of the statement has no amount, or a date outside its days.", ['line' => $line]);
            }

            $sum = $sum->plus($row->amount);
        }

        if (! $sum->equals($closing)) {
            throw new InvalidStatement("The lines lead to {$sum}, but the statement closes with {$closing}.", ['sum' => (string) $sum, 'closing' => (string) $closing]);
        }
    }

    private function assertFollows(BankStatement $statement, ?BankStatement $previous, MoneyAccount $account): void
    {
        if ($previous === null) {
            return;
        }

        if (! $statement->starts_on->isAfter($previous->ends_on)) {
            throw new InvalidStatement("The last statement of account [{$account->account->code}] already goes to {$previous->ends_on->format('Y-m-d')}.", ['statement' => $previous->id]);
        }

        if ($statement->opening_balance !== $previous->closing_balance) {
            throw new InvalidStatement(
                "The statement opens with {$statement->openingMoney()}, but the one before it closed with {$previous->closingMoney()}.",
                ['statement' => $previous->id, 'opening' => (string) $statement->openingMoney(), 'closing' => (string) $previous->closingMoney()],
            );
        }
    }

    private function assertOwn(BankStatement $statement): void
    {
        if ($statement->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The statement does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'statement' => $statement->id]);
        }
    }

    /**
     * Works on a statement as it is now, under the ledger lock.
     *
     * @template T
     *
     * @param  Closure(BankStatement): T  $work
     * @return T
     */
    private function work(BankStatement $statement, Closure $work, bool $isComplete = false): mixed
    {
        $this->assertOwn($statement);

        try {
            return DB::transaction(function () use ($statement, $work, $isComplete): mixed {
                $this->sequences->lockLedger($this->entity);
                $statement = $this->sequences->lockRow($statement);
                $statement->setRelation('lines', $statement->lines()->lockForUpdate()->get());

                if ($statement->isComplete() !== $isComplete) {
                    throw new InvalidReconciliation($isComplete ? 'The statement is not complete.' : 'The statement is complete. Reopen it first.', ['statement' => $statement->id]);
                }

                return $work($statement);
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody else was first, but the host's transaction is too old to see it.
            throw new InvalidReconciliation('An entry was matched in the meantime. Try again.', ['statement' => $statement->id]);
        }
    }
}
