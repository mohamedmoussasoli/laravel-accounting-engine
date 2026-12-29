<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetControl;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetScope;
use MohamedMoussaSoli\Accounting\Closing\DeferralKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\ConcurrencyTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

uses(ConcurrencyTestCase::class, DatabaseMigrations::class);

beforeEach(function () {
    $this->books = Books::open();
    $this->entry = fn () => $this->books->journal()->on('2027-01-15')->debit('rent_expense', egp('1'))->credit('main_cash', egp('1'));
});

afterEach(function () {
    if (isset($this->books)) {
        expect($this->books->verifier()->problems())->toBe([]);
    }
});

it('posts every part of a deferral once', function () {
    $insurance = $this->books->deferrals()->create('Insurance', DeferralKind::PrepaidExpense, 'rent_expense', egp('12'), '2027-01-01', '2027-12-31');
    $posted = array_sum(array_map(fn (string $line) => (int) str_replace('posted ', '', $line), race(array_fill(0, 8, 'run_deferrals'), 1)));

    expect($posted)->toBe(6)
        ->and(JournalEntry::query()->count())->toBe(6)
        ->and($this->books->deferrals()->outstanding($insurance)->amount())->toBe('6.00');
});

it('never spends more than a budget has', function () {
    $this->books->budgets()->set($this->books->budgets()->create(FiscalYear::query()->sole(), 'Main', BudgetControl::Block, BudgetScope::Year), '5210', egp('10'));
    $results = array_count_values(race([...array_fill(0, 5, 'spend'), ...array_fill(0, 3, 'spend_in_snapshot')], 4));

    // Whoever read before the others wrote is told to try again, but five of them never do.
    expect($results['posted'])->toBe(10)
        ->and(array_diff(array_keys($results), ['posted', 'BudgetExceeded', 'OutdatedRecord']))->toBe([])
        ->and($this->books->balance('5210')->base->amount())->toBe('10.00');
});

it('shares a cost once, however many ask for it', function () {
    $this->books->features()->enable('allocations');
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'A', 'A');
    ($this->entry)()->post();
    $this->books->allocations()->create('Rest', ['5200'], 'cost_center', null, ['A' => 1]);

    expect(array_count_values(race(array_fill(0, 8, 'allocate'), 1)))->toEqual(['posted' => 1, 'nothing' => 7]);
});

it('submits an entry once, and decides on it once', function () {
    $this->books->features()->enable('approvals');
    $this->books->approvals()->allow('dina');

    expect(race(array_fill(0, 8, 'submit_same_key'), 1))->toBe(array_fill(0, 8, 'pending'))->and(JournalEntry::query()->count())->toBe(1);

    $results = array_count_values(race([...array_fill(0, 4, 'approve'), ...array_fill(0, 4, 'reject')], 1));
    $decided = JournalEntry::query()->sole()->status->value;

    expect($results)->toEqual([$decided => 1, 'EntryNotPending' => 7]);
});
