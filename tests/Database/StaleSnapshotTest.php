<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetControl;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetScope;
use MohamedMoussaSoli\Accounting\Closing\DeferralKind;
use MohamedMoussaSoli\Accounting\EntityAccounting;
use MohamedMoussaSoli\Accounting\Exceptions\AlreadyReversed;
use MohamedMoussaSoli\Accounting\Exceptions\DuplicateReference;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InsufficientFunds;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCheque;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReconciliation;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidStatement;
use MohamedMoussaSoli\Accounting\Exceptions\OutdatedRecord;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Finance\Banking\StatementRow;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanTerms;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\DatabaseTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

uses(DatabaseTestCase::class, DatabaseMigrations::class);

/*
 * On MySQL a host transaction that has already read something keeps seeing the
 * database as it was then. Somebody else can finish the same work meanwhile,
 * and only a unique index can tell.
 */
beforeEach(function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Only MySQL keeps a snapshot by default.');
    }

    $this->books = Books::open();
    $this->customer = Customer::query()->create(['name' => 'Ali']);
    $this->books->moneyAccounts()->openBank('main_bank');
    $this->books->moneyAccounts()->openBank('petty_cash');
    config(['database.connections.other' => config('database.connections.testing')]);

    $this->elsewhere = function (Closure $work): mixed {
        DB::setDefaultConnection('other');

        try {
            return $work(Accounting::for('ACME'));
        } finally {
            DB::setDefaultConnection('testing');
        }
    };

    // Reads first, lets the other connection commit, then does its own work.
    $this->late = fn (Closure $theirs, Closure $ours): array => DB::transaction(function () use ($theirs, $ours): array {
        DB::table('acc_journal_entries')->count();
        $first = ($this->elsewhere)($theirs);
        expect(DB::table('acc_journal_entries')->where('id', $first->entry_id ?? $first->id)->exists())->toBeFalse();

        return [$first->id, $ours($this->books)->id];
    });
});

afterEach(function () {
    if (isset($this->books)) {
        DB::purge('other');
        expect($this->books->verifier()->problems())->toBe([]);
    }
});

it('returns what somebody else just finished', function (Closure $work) {
    [$first, $second] = ($this->late)($work->bindTo($this), $work->bindTo($this));

    expect($second)->toBe($first);
})->with([
    'entry' => [fn (EntityAccounting $books) => $books->journal()->idempotencyKey('k')->on('2027-01-10')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post()],
    'transfer' => [fn (EntityAccounting $books) => $books->transfers()->send(egp('1'))->from('main_bank')->to('petty_cash')->idempotencyKey('k')->on('2027-01-10')->post()],
    'custody' => [fn (EntityAccounting $books) => $books->custodies()->give($this->customer, egp('1'))->from('main_bank')->idempotencyKey('k')->on('2027-01-10')->post()],
    'cheque' => [fn (EntityAccounting $books) => $books->cheques()->receive($this->customer, egp('1'))->number('5')->idempotencyKey('k')->on('2027-01-10')->post()],
    'draft' => [fn (EntityAccounting $books) => $books->journal()->idempotencyKey('k')->on('2027-01-10')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft()],
    'payment' => [fn (EntityAccounting $books) => $books->payments()->receive($this->customer, egp('1'))->idempotencyKey('k')->on('2027-01-10')->through('main_cash')->post()],
    'invoice' => [fn (EntityAccounting $books) => $books->documents()->invoice($this->customer)->idempotencyKey('k')->on('2027-01-10')->line('A', '1')->issue()],
]);

it('notices work that was finished while it waited for the lock', function (Closure $work) {
    $first = null;

    // Right after the first look for the key, before the ledger is locked.
    DB::listen(function (QueryExecuted $query) use (&$first, $work) {
        if ($first === null && $query->connectionName === 'testing' && str_contains($query->sql, 'idempotency_key')) {
            $first = 0;
            $first = ($this->elsewhere)($work->bindTo($this))->id;
        }
    });

    expect($work->bindTo($this)($this->books)->id)->toBe($first)->toBeGreaterThan(0);
})->with([
    'entry' => [fn (EntityAccounting $books) => $books->journal()->idempotencyKey('k')->on('2027-01-10')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post()],
    'payment' => [fn (EntityAccounting $books) => $books->payments()->receive($this->customer, egp('1'))->idempotencyKey('k')->on('2027-01-10')->through('main_cash')->post()],
    'invoice' => [fn (EntityAccounting $books) => $books->documents()->invoice($this->customer)->idempotencyKey('k')->on('2027-01-10')->line('A', '1')->issue()],
]);

it('refuses what somebody else just made impossible', function (Closure $theirs, Closure $ours, string $exception) {
    expect(fn () => ($this->late)($theirs->bindTo($this), $ours->bindTo($this)))->toThrow($exception);
})->with([
    'key used for another entry' => [
        fn (EntityAccounting $books) => $books->journal()->idempotencyKey('k')->on('2027-01-10')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post(),
        fn (EntityAccounting $books) => $books->journal()->idempotencyKey('k')->on('2027-01-10')->debit('main_cash', egp('2'))->credit('capital', egp('2'))->post(),
        IdempotencyConflict::class,
    ],
    'supplier bill entered twice' => [
        fn (EntityAccounting $books) => $books->documents()->bill($this->customer)->reference('F-1')->on('2027-01-10')->line('A', '1', account: 'inventory')->issue(),
        fn (EntityAccounting $books) => $books->documents()->bill($this->customer)->reference('F-1')->on('2027-01-10')->line('A', '1', account: 'inventory')->issue(),
        DuplicateReference::class,
    ],
    'cheque entered twice' => [
        fn (EntityAccounting $books) => $books->cheques()->receive($this->customer, egp('1'))->number('5')->on('2027-01-10')->post(),
        fn (EntityAccounting $books) => $books->cheques()->receive($this->customer, egp('1'))->number('5')->on('2027-01-10')->post(),
        InvalidCheque::class,
    ],
]);

it('does not reverse what somebody else just reversed', function () {
    $entry = $this->books->journal()->on('2027-01-10')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();
    $reverse = fn (EntityAccounting $books) => $books->reverse($entry->newQuery()->findOrFail($entry->id), '2027-01-11');

    expect(fn () => ($this->late)(fn ($books) => $books->reverse($entry->fresh(), '2027-01-11'), $reverse))->toThrow(AlreadyReversed::class);
});

it('does not spend cash that somebody else just spent', function (string $theirs, string $ours) {
    $this->books->moneyAccounts()->openCash('main_cash');
    $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('10'))->post();
    $spend = fn (string $on) => fn (EntityAccounting $books) => $books->journal()->on($on)->debit('rent_expense', egp('6'))->credit('main_cash', egp('6'))->post();

    expect(fn () => ($this->late)($spend($theirs), $spend($ours)))->toThrow(InsufficientFunds::class)
        ->and($this->books->moneyAccounts()->balance('main_cash')->amount())->toBe('4.00');
})->with([
    'the same day' => ['2027-01-10', '2027-01-10'],
    'a later day' => ['2027-01-20', '2027-01-10'],
    'an earlier day' => ['2027-01-10', '2027-01-20'],
    'a later month, the first of its kind' => ['2027-03-10', '2027-01-10'],
    'an earlier month, the first of its kind' => ['2027-02-10', '2027-03-10'],
]);

it('does not build on something that somebody else just changed', function (Closure $start, Closure $theirs, Closure $ours) {
    $row = $start($this->books, $this->customer);

    expect(fn () => DB::transaction(function () use ($row, $theirs, $ours) {
        DB::table('acc_journal_entries')->count();
        ($this->elsewhere)(fn (EntityAccounting $books) => $theirs($books, $row->fresh(), $this->customer));
        $ours($this->books, $row->fresh());
    }))->toThrow(OutdatedRecord::class);

    // In a transaction of its own it works.
    expect($ours($this->books, $row->fresh())->is($row))->toBeTrue();
})->with([
    'a cheque that was collected' => [
        fn (EntityAccounting $books, $customer) => $books->cheques()->receive($customer, egp('10'))->number('5')->on('2027-01-10')->post(),
        fn (EntityAccounting $books, $cheque) => $books->cheques()->collect($cheque, '2027-01-11', 'main_bank'),
        fn (EntityAccounting $books, $cheque) => $books->cheques()->bounce($cheque, '2027-01-12'),
    ],
    'a cheque that was endorsed' => [
        fn (EntityAccounting $books, $customer) => $books->cheques()->receive($customer, egp('10'))->number('5')->on('2027-01-10')->post(),
        fn (EntityAccounting $books, $cheque, $customer) => $books->cheques()->endorse($cheque, $customer, '2027-01-11'),
        fn (EntityAccounting $books, $cheque) => $books->cheques()->reopen($cheque, '2027-01-12'),
    ],
    'a transfer that arrived' => [
        fn (EntityAccounting $books) => $books->transfers()->send(egp('10'))->from('main_bank')->to('petty_cash')->on('2027-01-10')->inTransit()->post(),
        fn (EntityAccounting $books, $transfer) => $books->transfers()->arrive($transfer, '2027-01-11'),
        fn (EntityAccounting $books, $transfer) => $books->transfers()->void($transfer),
    ],
]);

it('does not match what somebody else just matched', function (bool $sameLine) {
    $post = fn () => $this->books->journal()->on('2027-01-10')->debit('main_bank', egp('5'))->credit('capital', egp('5'))->post();
    [$first, $second] = [$post(), $post()];
    $statement = $this->books->bankReconciliation()->import('main_bank', '2027-01-01', '2027-01-31', egp('0'), egp('10'), [new StatementRow('2027-01-10', egp('5')), new StatementRow('2027-01-10', egp('5'))]);
    $lines = $statement->lines()->get();
    $match = fn (int $line, JournalEntry $entry) => fn (EntityAccounting $books) => $books->bankReconciliation()->match($statement->fresh(), $lines[$line], $entry->fresh());
    $theirs = fn (EntityAccounting $books) => tap($first, fn () => $match(0, $first)($books));

    expect(fn () => DB::transaction(function () use ($match, $sameLine, $first, $second, $theirs) {
        DB::table('acc_journal_entries')->count();
        ($this->elsewhere)($theirs);
        $sameLine ? $match(0, $second)($this->books) : $match(1, $first)($this->books);
    }))->toThrow(InvalidReconciliation::class, $sameLine ? 'already matched' : 'in the meantime');
})->with(['the line of the bank' => true, 'the entry' => false]);

it('does not import a statement next to one that somebody else just imported', function () {
    $import = fn (string $to) => fn (EntityAccounting $books) => $books->bankReconciliation()->import('main_bank', '2027-01-01', $to, egp('0'), egp('0'), []);

    expect(fn () => DB::transaction(function () use ($import) {
        DB::table('acc_journal_entries')->count();
        ($this->elsewhere)($import('2027-01-31'));
        $import('2027-02-15')($this->books);
    }))->toThrow(InvalidStatement::class, 'already goes to');
});

it('does not add up a ledger that somebody else just posted to', function (Closure $work) {
    $sell = fn (EntityAccounting $books) => $books->journal()->on('2027-01-10')->debit('main_bank', usd('5'), rate: '48')->credit('sales_revenue', usd('5'), rate: '48')->post();
    $this->books->moneyAccounts()->remove('main_bank');
    $sell($this->books);

    expect(fn () => ($this->late)($sell, $work->bindTo($this)))->toThrow(OutdatedRecord::class, 'in the meantime')
        ->and($work->bindTo($this)($this->books))->not->toBeNull();
})->with([
    'revaluation' => [fn (EntityAccounting $books) => $books->revaluation()->post('2027-01-31', ['USD' => '50'])],
    'year end' => [fn (EntityAccounting $books) => $books->yearEnd()->close(FiscalYear::query()->firstOrFail())],
]);

it('does not post a day that somebody else just posted', function () {
    $this->books->recurring()->create('Rent', $this->books->journal()->on('2027-01-10')->debit('rent_expense', egp('1'))->credit('capital', egp('1')), times: 1);

    $entries = DB::transaction(function () {
        DB::table('acc_recurring_entries')->count();
        expect(($this->elsewhere)(fn (EntityAccounting $books) => $books->recurring()->run('2027-01-31')->entries))->toHaveCount(1);

        return $this->books->recurring()->run('2027-01-31')->entries;
    });

    expect($entries)->toBe([])->and(JournalEntry::query()->count())->toBe(1);
});

it('returns the entry that somebody else just submitted', function () {
    $this->books->features()->enable('approvals');
    $submit = fn (EntityAccounting $books) => $books->approvals()->post($books->journal()->idempotencyKey('k')->on('2027-01-10')->debit('main_cash', egp('1'))->credit('capital', egp('1')));
    [$first, $second] = ($this->late)($submit, $submit);

    expect($second)->toBe($first)->and(JournalEntry::query()->sole()->status)->toBe(EntryStatus::Pending);
});

it('does not plan with a ledger that somebody else just posted to', function (Closure $start, Closure $work) {
    $spend = fn (EntityAccounting $books) => $books->journal()->on('2027-01-10')->debit('rent_expense', egp('5'))->credit('capital', egp('5'))->post();
    $spend($this->books);
    $this->books->features()->enable('allocations');
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'A', 'A');
    $row = $start($this->books);

    expect(fn () => ($this->late)($spend, fn (EntityAccounting $books) => $work($books, $row->fresh())))->toThrow(OutdatedRecord::class, 'in the meantime')
        ->and($work($this->books, $row->fresh())->isPosted())->toBeTrue();
})->with([
    'a budget' => [
        fn (EntityAccounting $books) => $books->budgets()->set($books->budgets()->create(FiscalYear::query()->sole(), 'Main', BudgetControl::Block, BudgetScope::Year), '5210', egp('15')),
        fn (EntityAccounting $books) => $books->journal()->on('2027-01-10')->debit('rent_expense', egp('5'))->credit('capital', egp('5'))->post(),
    ],
    'an allocation' => [
        fn (EntityAccounting $books) => $books->allocations()->create('Rest', ['5200'], 'cost_center', null, ['A' => 1]),
        fn (EntityAccounting $books, $allocation) => $books->allocations()->post($allocation, '2027-01-01', '2027-01-31'),
    ],
    'the rest of a deferral' => [
        fn (EntityAccounting $books) => $books->deferrals()->create('Insurance', DeferralKind::PrepaidExpense, 'rent_expense', egp('12'), '2027-01-01', '2027-12-31'),
        fn (EntityAccounting $books, $deferral) => $books->deferrals()->finish($deferral, '2027-01-31'),
    ],
]);

it('does not post a part of a deferral that somebody else just posted', function () {
    $this->books->deferrals()->create('Insurance', DeferralKind::PrepaidExpense, 'rent_expense', egp('12'), '2027-01-01', '2027-12-31');

    $entries = DB::transaction(function () {
        DB::table('acc_deferral_parts')->count();
        expect(($this->elsewhere)(fn (EntityAccounting $books) => $books->deferrals()->run('2027-01-31')->entries))->toHaveCount(1);

        return $this->books->deferrals()->run('2027-01-31')->entries;
    });

    expect($entries)->toBe([])->and(JournalEntry::query()->count())->toBe(1);
});

it('does not work on an asset or a loan that somebody else just changed', function (Closure $start, Closure $work) {
    $this->books->features()->enable('loans');
    $this->books->journal()->on('2027-01-01')->debit('main_bank', egp('100'))->credit('capital', egp('100'))->post();
    $row = $start($this->books);
    $entries = JournalEntry::query()->count();

    expect(fn () => DB::transaction(function () use ($work, $row) {
        $row->newQuery()->count();
        ($this->elsewhere)(fn (EntityAccounting $books) => $work($books, $row->newQuery()->findOrFail($row->id)));
        $work($this->books, $row);
    }))->toThrow(OutdatedRecord::class, 'in the meantime')
        ->and(JournalEntry::query()->count())->toBe($entries + 1);
})->with([
    'sale of an asset' => [
        fn (EntityAccounting $books) => $books->assets()->acquire('Land', egp('10'))->on('2027-01-01')->payFrom('main_bank'),
        fn (EntityAccounting $books, Asset $asset) => $books->assets()->sell($asset, egp('12'), '2027-01-10'),
    ],
    'installment of a loan' => [
        fn (EntityAccounting $books) => $books->loans()->borrow('Bank', egp('10'), LoanTerms::equalPrincipal('0', 2))->on('2027-01-01')->through('main_bank'),
        fn (EntityAccounting $books, Loan $loan) => $books->loans()->pay($loan)->on('2027-01-10')->through('main_bank'),
    ],
]);
