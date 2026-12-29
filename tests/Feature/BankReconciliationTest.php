<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoneyAccount;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReconciliation;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidStatement;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Finance\Banking\ReconciliationKind;
use MohamedMoussaSoli\Accounting\Finance\Banking\StatementRow;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatementLine;
use MohamedMoussaSoli\Accounting\Finance\Models\ReconciledLine;
use MohamedMoussaSoli\Accounting\Finance\Models\Reconciliation;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->account = $this->books->moneyAccounts()->openBank('main_bank');
    $this->bank = $this->books->bankReconciliation();
    // Above zero for money in, on the books.
    $this->book = function (string $amount, string $on, ?string $reference = null): JournalEntry {
        $money = egp(ltrim($amount, '-'));
        [$to, $from] = str_starts_with($amount, '-') ? ['rent_expense', 'main_bank'] : ['main_bank', 'sales_revenue'];

        return $this->books->journal()->on($on)->debit($to, $money, reference: $reference)->credit($from, $money, reference: $reference)->post();
    };
    $this->import = function (string $opening, string $closing, array $rows, string $from = '2027-01-01', string $to = '2027-01-31') {
        $rows = array_map(fn (array $row) => new StatementRow($row[0], egp($row[1]), $row[3] ?? null, $row[2] ?? null), $rows);

        return $this->bank->import('main_bank', $from, $to, egp($opening), egp($closing), $rows);
    };
    $this->kinds = fn (BankStatement $statement) => $statement->reconciliations()->get()->map(fn (Reconciliation $match) => $match->kind->value)->all();
    $this->amounts = fn (array $lines) => array_map(fn (array $line) => $line['amount'], $lines);
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

// ---- the golden example of the plan

it('reconciles a whole statement, down to the last pound', function () {
    $this->books->periods()->createYear('2026-01-01');
    ($this->book)('5000', '2026-12-15');
    ($this->book)('1000', '2027-01-05', 'DEP-1');
    ($this->book)('-300', '2027-01-10', 'CHQ-9');
    ($this->book)('-300', '2027-01-11', 'CHQ-10');
    ($this->book)('250', '2027-01-15');
    ($this->book)('150', '2027-01-15');
    ($this->book)('-700', '2027-01-31', 'CHQ-11'); // still on its way

    $statement = ($this->import)('5000', '5783.50', [
        ['2027-01-06', '1000', 'dep-1 ', 'Deposit'],
        ['2027-01-12', '-300', 'CHQ-10', 'Cheque'],
        ['2027-01-12', '-300', 'CHQ-9', 'Cheque'],
        ['2027-01-16', '400', null, 'Two deposits in one'],
        ['2027-01-31', '-25', null, 'Charges'],
        ['2027-01-31', '8.50', null, 'Interest'],
    ]);
    expect(($this->kinds)($statement))->toBe(['opening']);

    expect($this->bank->autoMatch($statement))->toHaveCount(3);
    $report = $this->bank->report($statement);
    expect($report->isReconciled())->toBeFalse()
        ->and($report->bank->amount())->toBe('5783.50')
        ->and($report->books->amount())->toBe('5100.00')
        ->and(($this->amounts)($report->toArray()['outstanding']))->toBe(['250.00', '150.00', '-700.00'])
        ->and(($this->amounts)($report->toArray()['unrecorded']))->toBe(['400.00', '-25.00', '8.50'])
        ->and($report->difference->isZero())->toBeTrue()
        ->and(fn () => $this->bank->complete($statement))->toThrow(InvalidReconciliation::class, '3 of its lines are not matched');

    // By hand: one line of the bank for two of ours, then what only the bank knew.
    $lines = $statement->lines()->get();
    $this->bank->match($statement, $lines[3], array_slice($report->outstanding, 0, 2));
    $charge = $this->bank->record($lines[4], 'bank_charges');
    $interest = $this->bank->record($lines[5], 'other_income', memo: 'Interest of January');

    expect($charge->memo)->toBe('Charges')
        ->and($charge->entry_date->format('Y-m-d'))->toBe('2027-01-31')
        ->and($charge->source->is($statement))->toBeTrue()
        ->and($interest->memo)->toBe('Interest of January')
        ->and($this->books->balance('5301')->base->amount())->toBe('25.00')
        ->and($this->books->balance('4201')->base->amount())->toBe('8.50');

    $statement = $this->bank->complete($statement);
    $report = $this->bank->report($statement);
    expect($statement->refresh()->isComplete())->toBeTrue()
        ->and($report->isReconciled())->toBeTrue()
        // 5,083.50 in the books and a cheque of 700 that nobody cashed yet.
        ->and($report->books->amount())->toBe('5083.50')
        ->and(($this->amounts)($report->toArray()['outstanding']))->toBe(['-700.00'])
        ->and(($this->kinds)($statement))->toBe(['opening', 'automatic', 'automatic', 'automatic', 'manual', 'recorded', 'recorded']);

    // The cheque is cashed in February. January still says what it said.
    $february = ($this->import)('5783.50', '5083.50', [['2027-02-03', '-700', 'CHQ-11']], '2027-02-01', '2027-02-28');
    $this->bank->autoMatch($february);
    $this->bank->complete($february);
    expect($this->bank->report($february)->outstanding)->toBe([])
        ->and($this->bank->report($statement)->toArray())->toBe($report->toArray());
});

// ---- importing

it('keeps what the statement says', function () {
    $statement = $this->bank->import($this->account, '2027-01-01', '2027-01-31', egp('100'), egp('90'), [new StatementRow('2027-01-02', egp('-30'), 'Fuel', 'R1'), new StatementRow('2027-01-02', egp('20'))], 'JAN')->refresh();

    expect($statement->only(['reference', 'opening_balance', 'closing_balance', 'completed_on']))->toBe(['reference' => 'JAN', 'opening_balance' => 10000, 'closing_balance' => 9000, 'completed_on' => null])
        ->and([$statement->starts_on->format('Y-m-d'), $statement->ends_on->format('Y-m-d')])->toBe(['2027-01-01', '2027-01-31'])
        ->and($statement->openingMoney()->amount())->toBe('100.00')
        ->and($statement->lines()->get()->map(fn (BankStatementLine $line) => [$line->position, $line->booked_on->format('Y-m-d'), $line->amount, $line->description, $line->reference])->all())
        ->toBe([[1, '2027-01-02', -3000, 'Fuel', 'R1'], [2, '2027-01-02', 2000, null, null]])
        ->and(AuditEvent::query()->where('event', 'statement.imported')->sole()->payload)->toEqual(['account' => '1110', 'to' => '2027-01-31', 'closing' => (string) egp('90')]);
});

it('takes a statement of many lines, or of none', function () {
    $rows = array_fill(0, 250, ['2027-01-05', '1']);
    $long = ($this->import)('0', '250', $rows);
    $empty = ($this->import)('250', '250', [], '2027-02-01', '2027-02-28');

    expect($long->lines()->pluck('position')->all())->toBe(range(1, 250))
        ->and($empty->lines()->count())->toBe(0);
});

it('refuses a statement that does not add up', function (array $statement, string $message) {
    ($this->import)('0', '100', [['2027-01-05', '100']]);

    expect(fn () => ($this->import)(...$statement))->toThrow(InvalidStatement::class, $message)
        ->and(BankStatement::query()->count())->toBe(1)
        ->and(BankStatementLine::query()->count())->toBe(1);
})->with([
    'the lines lead elsewhere' => [['100', '111', [['2027-02-01', '10']], '2027-02-01', '2027-02-28'], 'lead to 110.00 EGP, but the statement closes with 111.00 EGP'],
    'it opens with something else' => [['99', '99', [], '2027-02-01', '2027-02-28'], 'opens with 99.00 EGP, but the one before it closed with 100.00 EGP'],
    'it overlaps the one before' => [['100', '100', [], '2027-01-31', '2027-02-28'], 'already goes to 2027-01-31'],
    'it ends before it starts' => [['100', '100', [], '2027-02-02', '2027-02-01'], 'ends before it starts'],
    'a line from before' => [['100', '101', [['2027-01-31', '1']], '2027-02-01', '2027-02-28'], 'Line 1'],
    'a line from after' => [['100', '102', [['2027-02-28', '1'], ['2027-03-01', '1']], '2027-02-01', '2027-02-28'], 'Line 2'],
    'a line of nothing' => [['100', '100', [['2027-02-01', '0']], '2027-02-01', '2027-02-28'], 'Line 1'],
]);

it('refuses a statement of the wrong account or currency', function () {
    $this->books->moneyAccounts()->openCash('main_cash');
    $import = fn ($account, $opening, $closing, $rows = []) => $this->bank->import($account, '2027-01-01', '2027-01-31', $opening, $closing, $rows);

    expect(fn () => $import('main_cash', egp('0'), egp('0')))->toThrow(InvalidStatement::class, 'cash box')
        ->and(fn () => $import('petty_cash', egp('0'), egp('0')))->toThrow(InvalidMoneyAccount::class)
        ->and(fn () => $import('main_bank', usd('0'), egp('0')))->toThrow(CurrencyMismatch::class, 'must be in EGP, not USD')
        ->and(fn () => $import('main_bank', egp('0'), usd('0')))->toThrow(CurrencyMismatch::class)
        ->and(fn () => $import('main_bank', egp('0'), egp('0'), [new StatementRow('2027-01-02', usd('1'))]))->toThrow(CurrencyMismatch::class);
});

// ---- the opening balance

it('covers the opening entry of the books, whatever its date', function () {
    $this->books->openingBalances('2027-01-01')->debit('main_bank', egp('800'))->credit('capital', egp('800'))->post();
    ($this->book)('5', '2027-01-01');

    expect(($this->kinds)(($this->import)('800', '805', [['2027-01-02', '5']])))->toBe(['opening']);
});

it('asks which entries the opening balance does not cover', function () {
    $this->books->periods()->createYear('2026-01-01');
    ($this->book)('5000', '2026-12-15');
    $late = ($this->book)('-200', '2026-12-30');
    $statement = ($this->import)('5000', '4800', [['2027-01-03', '-200']]);
    expect(($this->kinds)($statement))->toBe([])
        ->and(fn () => $this->bank->matchOpening($statement))->toThrow(InvalidReconciliation::class, 'bank has 5000.00 EGP and the books have 4800.00 EGP');

    $match = $this->bank->matchOpening($statement, [$late]);
    expect($match->kind)->toBe(ReconciliationKind::Opening)
        ->and($match->journalLines()->count())->toBe(1)
        ->and(fn () => $this->bank->matchOpening($statement, [$late]))->toThrow(InvalidReconciliation::class, 'only once');

    $this->bank->autoMatch($statement);
    expect($this->bank->complete($statement)->isComplete())->toBeTrue();
    $next = ($this->import)('4800', '4800', [], '2027-02-01', '2027-02-28');
    expect(fn () => $this->bank->matchOpening($next))->toThrow(InvalidReconciliation::class, 'first statement');
});

it('shows an opening balance that nobody matched as a difference', function () {
    $statement = ($this->import)('5000', '5000', []);

    expect($this->bank->report($statement)->difference->amount())->toBe('5000.00')
        ->and(fn () => $this->bank->complete($statement))->toThrow(InvalidReconciliation::class, '0 of its lines are not matched, and 5000.00 EGP is not explained');
});

// ---- matching by itself

it('leaves whatever is in doubt to a person', function (array $books, array $rows, int $matched) {
    foreach ($books as $book) {
        ($this->book)(...$book);
    }

    $sum = array_sum(array_map(fn (array $row) => (int) $row[1], $rows));
    $statement = ($this->import)('0', (string) $sum, $rows);
    expect($this->bank->autoMatch($statement))->toHaveCount($matched)
        ->and($this->bank->autoMatch($statement))->toBe([]);
})->with([
    'two of ours for one of the bank' => [[['10', '2027-01-05'], ['10', '2027-01-06']], [['2027-01-06', '10']], 0],
    'two of the bank for one of ours' => [[['10', '2027-01-05']], [['2027-01-05', '10'], ['2027-01-06', '10']], 0],
    'the reference decides' => [[['10', '2027-01-05', 'A'], ['10', '2027-01-06', 'B']], [['2027-01-06', '10', 'a']], 1],
    'the reference decides one, which settles the other' => [[['10', '2027-01-05', 'A'], ['10', '2027-01-06']], [['2027-01-06', '10', 'A'], ['2027-01-06', '10']], 2],
    'the same reference twice' => [[['10', '2027-01-05', 'A'], ['10', '2027-01-06', 'A']], [['2027-01-06', '10', 'A']], 0],
    'the same reference, far apart' => [[['10', '2027-01-01', 'A']], [['2027-01-30', '10', 'A']], 1],
    'the same reference, another amount' => [[['10', '2027-01-05', 'A']], [['2027-01-05', '11', 'A']], 0],
    'the other way round' => [[['10', '2027-01-05']], [['2027-01-05', '-10']], 0],
    'five days apart' => [[['10', '2027-01-05']], [['2027-01-10', '10']], 1],
    'five days apart, the books later' => [[['10', '2027-01-15']], [['2027-01-10', '10']], 1],
    'six days apart' => [[['10', '2027-01-05']], [['2027-01-11', '10']], 0],
]);

it('takes as many days as it is told', function () {
    ($this->book)('10', '2027-01-05');
    $statement = ($this->import)('0', '10', [['2027-01-11', '10']]);
    expect($this->bank->autoMatch($statement, 0))->toBe([]);

    config(['accounting.finance.reconciliation.days' => 6]);
    expect($this->bank->autoMatch($statement))->toHaveCount(1);
});

it('sets an entry and its reversal off against each other', function () {
    $wrong = ($this->book)('75', '2027-01-05');
    $this->books->reverse($wrong, '2027-01-08');
    $later = ($this->book)('30', '2027-01-20');
    $this->books->reverse($later, '2027-02-02');
    $statement = ($this->import)('0', '0', []);

    expect(array_map(fn (Reconciliation $match) => $match->kind, $this->bank->autoMatch($statement)))->toBe([ReconciliationKind::Offset])
        ->and($statement->reconciliations()->sole()->journalLines()->count())->toBe(2)
        ->and(($this->amounts)($this->bank->report($statement)->toArray()['outstanding']))->toBe(['30.00'])
        ->and($this->bank->complete($statement)->isComplete())->toBeTrue();
});

it('looks at one account only', function () {
    $this->books->moneyAccounts()->openBank('petty_cash');
    $this->books->journal()->on('2027-01-05')->debit('petty_cash', egp('10'))->credit('sales_revenue', egp('10'))->post();
    Books::open('OTHER')->journal()->on('2027-01-05')->debit('main_bank', egp('10'))->credit('sales_revenue', egp('10'))->post();
    $draft = $this->books->journal()->on('2027-01-05')->debit('main_bank', egp('10'))->credit('sales_revenue', egp('10'))->saveDraft();
    $statement = ($this->import)('0', '10', [['2027-01-05', '10']]);

    expect($this->bank->autoMatch($statement))->toBe([])
        ->and($this->bank->report($statement)->outstanding)->toBe([])
        ->and(fn () => $this->bank->match($statement, $statement->lines()->get()->all(), $draft))->toThrow(InvalidReconciliation::class, 'not on this account');
});

// ---- matching by hand

it('accepts money the bank had before the books did', function () {
    $entry = ($this->book)('10', '2027-02-05');
    $statement = ($this->import)('0', '10', [['2027-01-31', '10']]);
    $this->bank->match($statement, $statement->lines()->sole(), $entry->lines[0]);
    $report = $this->bank->report($statement);

    expect($report->books->isZero())->toBeTrue()
        ->and(($this->amounts)($report->toArray()['early']))->toBe(['10.00'])
        ->and($report->isReconciled())->toBeTrue();
});

it('lets lines of one side cancel each other', function () {
    $statement = ($this->import)('0', '0', [['2027-01-05', '10', null, 'Error of the bank'], ['2027-01-06', '-10', null, 'Corrected']]);
    $match = $this->bank->match($statement, $statement->lines()->get()->all(), []);

    expect($match->statementLines()->count())->toBe(2)->and($match->kind)->toBe(ReconciliationKind::Manual)
        ->and($this->bank->complete($statement)->isComplete())->toBeTrue();
});

it('counts a line that is given twice once', function () {
    $entry = ($this->book)('10', '2027-01-05');
    $statement = ($this->import)('0', '20', [['2027-01-05', '10'], ['2027-01-05', '10']]);
    $line = $statement->lines()->first();

    expect(fn () => $this->bank->match($statement, $statement->lines()->get()->all(), [$entry, $entry]))->toThrow(InvalidReconciliation::class, 'bank has 20.00 EGP and the books have 10.00 EGP')
        ->and($this->bank->match($statement, [$line, $line], [$entry, $entry->lines[0]])->journalLines()->count())->toBe(1);
});

it('refuses a match that cannot be right', function () {
    $entry = ($this->book)('10', '2027-01-05');
    $other = ($this->book)('10', '2027-01-06');
    $statement = ($this->import)('0', '20', [['2027-01-05', '10'], ['2027-01-06', '10']]);
    [$first, $second] = $statement->lines()->get()->all();
    $this->bank->match($statement, $first, $entry);
    $next = ($this->import)('20', '30', [['2027-02-01', '10']], '2027-02-01', '2027-02-28');
    $stranger = Books::open('OTHER')->bankReconciliation();

    expect(fn () => $this->bank->match($statement, $first, $other))->toThrow(InvalidReconciliation::class, 'Line 1 of the statement is already matched')
        ->and(fn () => $this->bank->match($statement, $second, $entry))->toThrow(InvalidReconciliation::class, 'already matched')
        ->and(fn () => $this->bank->match($statement, $second, $entry->lines[0]))->toThrow(InvalidReconciliation::class, 'already matched')
        ->and(fn () => $this->bank->match($statement, $next->lines()->sole(), $other))->toThrow(InvalidReconciliation::class, 'another statement')
        ->and(fn () => $this->bank->match($statement, [], []))->toThrow(InvalidReconciliation::class, 'nothing to match')
        ->and(fn () => $stranger->match($statement, $second, $other))->toThrow(EntityMismatch::class)
        ->and(fn () => $stranger->report($statement))->toThrow(EntityMismatch::class);
});

it('takes a match back', function () {
    $entry = ($this->book)('10', '2027-01-05');
    $statement = ($this->import)('0', '10', [['2027-01-05', '10']]);
    $match = $this->bank->match($statement, $statement->lines()->sole(), $entry);
    expect($statement->lines()->sole()->reconciliation->is($match))->toBeTrue();

    $this->bank->unmatch($match);

    expect(ReconciledLine::query()->count())->toBe(0)
        ->and($statement->lines()->sole()->reconciliation_id)->toBeNull()
        ->and(AuditEvent::query()->where('event', 'statement.unmatched')->sole()->payload)->toEqual(['reconciliation' => $match->id, 'kind' => 'manual'])
        ->and(fn () => $this->bank->unmatch($match))->toThrow(InvalidReconciliation::class, 'already undone')
        ->and($this->bank->autoMatch($statement))->toHaveCount(1);
});

// ---- what only the bank knew

it('records a payment of a customer that nobody told us about', function () {
    $ali = Customer::query()->create(['name' => 'Ali']);
    $invoice = $this->books->journal()->on('2027-01-02')->allowControlAccounts()->debit('accounts_receivable', egp('60'), $ali)->credit('sales_revenue', egp('60'))->post();
    $this->books->dimensions()->create('branch', 'Branch');
    $this->books->dimensions()->addValue('branch', 'CAIRO', 'Cairo');
    $statement = ($this->import)('0', '50', [['2027-01-05', '60', 'TT-1'], ['2027-01-06', '-10', 'FEE']]);
    [$paid, $fee] = $statement->lines()->get()->all();
    $entry = $this->bank->record($paid, 'accounts_receivable', $ali);
    $this->bank->record($fee, $this->books->account('5301'), dimensions: ['branch' => 'CAIRO']);

    $items = $this->books->openItems();
    $items->settle($items->behind($invoice)->sole(), $items->behind($entry)->sole());
    expect($items->of($ali))->toHaveCount(0)
        ->and($entry->memo)->toBe('Bank statement')
        ->and($entry->lines->pluck('reference')->all())->toBe(['TT-1', 'TT-1'])
        ->and(fn () => $this->bank->record($paid, 'other_income'))->toThrow(InvalidReconciliation::class, 'already matched')
        ->and($this->bank->complete($statement)->isComplete())->toBeTrue();
});

it('records on another day when the period is closed', function () {
    $statement = ($this->import)('0', '-10', [['2027-01-31', '-10']]);
    $line = $statement->lines()->sole();
    $this->books->periods()->close($this->books->periods()->on('2027-01-31'));
    expect(fn () => $this->bank->record($line, 'bank_charges'))->toThrow(PeriodClosed::class);

    $this->bank->record($line, 'bank_charges', on: '2027-02-01');
    expect(($this->amounts)($this->bank->report($statement)->toArray()['early']))->toBe(['-10.00'])
        ->and($this->bank->complete($statement)->isComplete())->toBeTrue();
});

it('works on an account in dollars', function () {
    $this->books->accounts()->create('1111', 'Dollars', AccountType::Asset, parent: '1100', monetary: true);
    $dollars = $this->books->moneyAccounts()->openBank($this->books->account('1111'), 'USD');
    $this->books->journal()->on('2027-01-05')->debit($dollars->account, usd('100'), rate: '50')->credit('sales_revenue', usd('100'), rate: '50')->post();
    // A revaluation changes what the dollars are worth, not how many there are.
    $this->books->journal()->on('2027-01-31')->debit($dollars->account, usd('0'), base: egp('200'))->credit('fx_gain_realized', egp('200'))->post();
    $statement = $this->bank->import($dollars, '2027-01-01', '2027-01-31', usd('0'), usd('98'), [new StatementRow('2027-01-06', usd('100')), new StatementRow('2027-01-07', usd('-2'))]);

    expect($this->bank->autoMatch($statement))->toHaveCount(1);
    $this->bank->record($statement->lines()->get()->last(), 'bank_charges', rate: '51');
    $report = $this->bank->report($statement);
    expect($report->books->equals(usd('98')))->toBeTrue()
        ->and($report->isReconciled())->toBeTrue()
        ->and($this->books->balance('5301')->base->amount())->toBe('102.00');
});

// ---- completing and going back

it('completes and reopens statements in order', function () {
    ($this->book)('10', '2027-01-05');
    $january = ($this->import)('0', '10', [['2027-01-05', '10']]);
    $february = ($this->import)('10', '10', [], '2027-02-01', '2027-02-28');
    expect(fn () => $this->bank->complete($february))->toThrow(InvalidReconciliation::class, 'earlier statement');

    $this->bank->autoMatch($january);
    expect(fn () => $this->bank->reopen($january))->toThrow(InvalidReconciliation::class, 'is not complete');
    $this->bank->complete($january);
    expect(fn () => $this->bank->complete($january))->toThrow(InvalidReconciliation::class, 'Reopen it first')
        ->and(fn () => $this->bank->autoMatch($january))->toThrow(InvalidReconciliation::class)
        ->and(fn () => $this->bank->unmatch($january->reconciliations()->sole()))->toThrow(InvalidReconciliation::class)
        ->and(fn () => $this->bank->discard($january))->toThrow(InvalidReconciliation::class);

    $this->bank->complete($february);
    expect(fn () => $this->bank->reopen($january))->toThrow(InvalidReconciliation::class, 'later statement');
    $this->bank->reopen($february);
    expect($this->bank->reopen($january)->refresh()->completed_on)->toBeNull()
        ->and(AuditEvent::query()->whereIn('event', ['statement.completed', 'statement.reopened'])->orderBy('id')->pluck('event')->all())
        ->toBe(['statement.completed', 'statement.completed', 'statement.reopened', 'statement.reopened']);
});

it('removes the newest statement and keeps the books', function () {
    $entry = ($this->book)('10', '2027-01-05');
    $january = ($this->import)('0', '5', [['2027-01-05', '10'], ['2027-01-31', '-5']]);
    $this->bank->autoMatch($january);
    $charge = $this->bank->record($january->lines()->get()->last(), 'bank_charges');
    $february = ($this->import)('5', '5', [], '2027-02-01', '2027-02-28');
    expect(fn () => $this->bank->discard($january))->toThrow(InvalidStatement::class, 'newest');

    $this->bank->discard($february);
    $this->bank->discard($january);
    expect([BankStatement::query()->count(), BankStatementLine::query()->count(), Reconciliation::query()->count(), ReconciledLine::query()->count()])->toBe([0, 0, 0, 0])
        ->and($charge->fresh()->isReversed())->toBeFalse()
        ->and(AuditEvent::query()->where('event', 'statement.discarded')->pluck('payload')->all())->toBe([['to' => '2027-02-28'], ['to' => '2027-01-31']]);

    // The right file this time.
    $january = ($this->import)('0', '5', [['2027-01-05', '10'], ['2027-01-31', '-5']]);
    expect($this->bank->autoMatch($january))->toHaveCount(2)
        ->and($this->bank->complete($january)->isComplete())->toBeTrue();
});

it('writes the report as CSV', function () {
    ($this->book)('10', '2027-01-05', 'A');
    $late = ($this->book)('7', '2027-02-02', 'L');
    $statement = ($this->import)('1', '6', [['2027-01-06', '7', 'L', 'Late'], ['2027-01-07', '-2', 'F', 'Fee']]);
    $this->bank->match($statement, $statement->lines()->first(), $late);
    $report = $this->bank->report($statement);

    expect($report->toCsv())->toBe(implode("\n", [
        'part,date,description,reference,amount',
        'books,2027-01-31,,,10.00',
        "outstanding,2027-01-05,{$report->outstanding[0]->entry->number},A,-10.00",
        "early,2027-02-02,{$late->number},L,7.00",
        'unrecorded,2027-01-07,Fee,F,-2.00',
        'difference,2027-01-31,,,1.00',
        'bank,2027-01-31,,,6.00',
        '',
    ]))
        ->and(json_decode(json_encode($report), true))->toBe([
            'account' => '1110', 'currency' => 'EGP', 'from' => '2027-01-01', 'to' => '2027-01-31', 'bank' => '6.00', 'books' => '10.00',
            'outstanding' => [['date' => '2027-01-05', 'description' => $report->outstanding[0]->entry->number, 'reference' => 'A', 'amount' => '10.00']],
            'early' => [['date' => '2027-02-02', 'description' => $late->number, 'reference' => 'L', 'amount' => '7.00']],
            'unrecorded' => [['date' => '2027-01-07', 'description' => 'Fee', 'reference' => 'F', 'amount' => '-2.00']],
            'difference' => '1.00',
            'reconciled' => false,
        ]);
});

it('cannot be switched off with a statement half done', function () {
    $statement = ($this->import)('0', '0', []);
    expect(fn () => $this->books->features()->disable('bank_reconciliation'))->toThrow(FeatureInUse::class, 'not reconciled yet');

    $this->bank->complete($statement);
    $this->books->features()->disable('bank_reconciliation');
    expect(fn () => ($this->import)('0', '0', [], '2027-02-01', '2027-02-28'))->toThrow(FeatureDisabled::class)
        ->and($this->bank->report($statement)->isReconciled())->toBeTrue()
        ->and(fn () => $this->books->moneyAccounts()->remove('main_bank'))->toThrow(InvalidMoneyAccount::class, 'statements')
        ->and(Books::open('OTHER')->features()->enabled('bank_reconciliation'))->toBeTrue();
});
