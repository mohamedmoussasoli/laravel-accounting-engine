<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\ConcurrencyTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

uses(ConcurrencyTestCase::class, DatabaseMigrations::class);

beforeEach(function () {
    $this->books = Books::open();
});

afterEach(function () {
    if (isset($this->books)) {
        expect($this->books->verifier()->problems())->toBe([]);
    }
});

it('revalues once, however many ask for it', function () {
    $this->books->journal()->on('2027-01-10')->debit('main_bank', usd('100'), rate: '48')->credit('capital', usd('100'), rate: '48')->post();

    expect(array_count_values(race(array_fill(0, 8, 'revalue'), 1)))->toEqual(['revaluation' => 1, 'nothing' => 7])
        ->and($this->books->balance('1110', '2027-01-31')->base->amount())->toBe('5000.00');
});

it('closes a year once, with everything that was posted before', function () {
    $results = array_count_values(race(['sell', 'close_year', 'sell', 'close_year', 'sell', 'close_year_in_snapshot'], 5));
    $sold = $results['posted'] ?? 0;

    // Whoever read before the others wrote is told to try again.
    if (! FiscalYear::query()->sole()->isClosed()) {
        $this->books->yearEnd()->close(FiscalYear::query()->sole());
    } else {
        expect($results['closed'])->toBe(1);
    }

    expect(array_diff(array_keys($results), ['posted', 'closed', 'PeriodClosed', 'InvalidYearEnd', 'OutdatedRecord']))->toBe([])
        ->and(JournalEntry::query()->where('type', 'closing')->count())->toBe($sold === 0 ? 0 : 1)
        ->and($this->books->balance('3201')->base->minor)->toBe($sold * 100)
        ->and($this->books->balance('4101')->base->isZero())->toBeTrue();
});

it('posts every day of a recurring entry once', function () {
    $rent = $this->books->recurring()->create('Rent', $this->books->journal()->on('2027-01-31')->debit('rent_expense', egp('1'))->credit('main_cash', egp('1')));
    $results = race([...array_fill(0, 7, 'run_recurring'), 'skip_recurring'], 1);
    $posted = array_sum(array_map(fn (string $line) => (int) str_replace('posted ', '', $line), $results));
    $days = $rent->entries()->get()->map(fn (JournalEntry $entry) => $entry->entry_date->format('Y-m-d'))->all();

    // The one that skips leaves out a day before, between or after the others.
    expect($results)->toContain('Rent')
        ->and($days)->toHaveCount($posted)
        ->and(array_unique($days))->toBe($days)
        ->and($posted)->toBeIn([5, 6])
        ->and($rent->fresh()->passed)->toBe($posted + 1);
});
