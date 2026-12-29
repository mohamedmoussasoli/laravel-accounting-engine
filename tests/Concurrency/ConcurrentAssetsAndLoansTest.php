<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanTerms;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\ConcurrencyTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

uses(ConcurrencyTestCase::class, DatabaseMigrations::class);

beforeEach(function () {
    $this->books = Books::open();
    $this->books->features()->enable('loans');
    $this->books->moneyAccounts()->openCash('main_cash');
    $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('100'))->credit('capital', egp('100'))->post();
});

afterEach(function () {
    if (isset($this->books)) {
        expect($this->books->verifier()->problems())->toBe([]);
    }
});

it('depreciates every month once', function () {
    $asset = $this->books->assets()->acquire('Loom', egp('12'))->on('2027-01-01')->straightLine(12)->payFrom('main_cash');
    $posted = array_sum(array_map(fn (string $line) => (int) str_replace('posted ', '', $line), race(array_fill(0, 8, 'run_depreciation'), 1)));

    expect($posted)->toBe(JournalEntry::query()->count() - 2)
        ->and($this->books->assets()->value($asset->fresh())->bookValue()->amount())->toBe('6.00');
});

it('sells an asset once, also while it is depreciated', function () {
    $this->books->assets()->acquire('Loom', egp('12'))->on('2027-01-01')->straightLine(12)->payFrom('main_cash');
    $results = array_count_values(race([...array_fill(0, 6, 'sell_asset'), ...array_fill(0, 2, 'run_depreciation')], 1));

    expect($results['FA-000001'])->toBe(1)->and($results['InvalidAsset'])->toBe(5)
        ->and($this->books->balance('1501')->base->isZero())->toBeTrue()
        ->and($this->books->balance('1590')->base->isZero())->toBeTrue();
});

it('accrues the interest of a month once', function () {
    $this->books->loans()->borrow('Bank', egp('1200'), LoanTerms::bullet('12', 12))->on('2027-01-01')->through('main_cash');

    expect(array_count_values(race(array_fill(0, 8, 'run_interest'), 1)))->toEqual(['posted 1' => 1, 'posted 0' => 7])
        ->and($this->books->balance('5302')->base->amount())->toBe('12.00');
});

it('pays an installment once for everybody who pays', function () {
    $loan = $this->books->loans()->borrow('Bank', egp('4'), LoanTerms::equalPrincipal('0', 4))->on('2027-01-01')->through('main_cash');
    $results = array_count_values(race([...array_fill(0, 4, 'pay_loan'), ...array_fill(0, 4, 'pay_loan_in_snapshot')], 2));

    // Four installments are there: never more are paid, and whoever saw an old one is told.
    expect($results['paid'])->toBeLessThanOrEqual(4)->toBeGreaterThan(0)
        ->and(array_diff(array_keys($results), ['paid', 'InvalidLoan', 'OutdatedRecord']))->toBe([])
        ->and($this->books->loans()->state($loan->fresh())->principal->amount())->toBe((4 - $results['paid']).'.00');
});
