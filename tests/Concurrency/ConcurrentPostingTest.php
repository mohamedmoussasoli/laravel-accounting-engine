<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\ConcurrencyTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

uses(ConcurrencyTestCase::class, DatabaseMigrations::class);

beforeEach(function () {
    $this->books = Books::open();
});

it('numbers parallel entries without gaps, repeats or deadlocks', function (string $task, int $entriesPerAttempt) {
    $numbers = race(array_fill(0, 6, $task), 15);
    $expected = 90 * $entriesPerAttempt;

    expect(array_filter($numbers, fn (string $number) => ! str_starts_with($number, 'GEN-')))->toBe([])
        ->and(array_unique($numbers))->toHaveCount(90)
        ->and(JournalEntry::query()->posted()->max('sequence_value'))->toBe($expected)
        ->and(JournalEntry::query()->posted()->count())->toBe($expected)
        ->and($this->books->balance('1101')->base->amount())->toBe("{$expected}.00")
        ->and($this->books->verifier()->problems())->toBe([]);
})->with([['post', 1], ['post_in_snapshot', 1], ['post_twice', 2]]);

it('posts once for one key', function () {
    $numbers = race(array_fill(0, 8, 'same_key'), 3);

    expect(array_unique($numbers))->toBe(['GEN-2027-000001'])->and(JournalEntry::query()->count())->toBe(1);
});

it('records a document once, even from an old snapshot', function () {
    Books::salesRule($this->books);
    Invoice::issue();

    expect(array_unique(race(array_fill(0, 8, 'record_in_snapshot'), 3)))->toBe(['GEN-2027-000001'])
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and($this->books->verifier()->problems())->toBe([]);
});

it('reverses once', function (string $task) {
    $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();

    $results = array_count_values(race(array_fill(0, 8, $task), 1));

    expect($results)->toHaveKey('AlreadyReversed', 7)->and(JournalEntry::query()->count())->toBe(2);
})->with(['reverse', 'reverse_in_snapshot']);

it('never posts into a period after it closed', function () {
    $results = race(['post', 'post_in_snapshot', 'post', 'post_in_snapshot', 'close'], 40);

    $posted = count(array_filter($results, fn (string $line) => str_starts_with($line, 'GEN-')));
    $closedAt = DB::table('acc_audit_events')->where('event', 'period.status_changed')->value('id');

    expect(array_diff(array_unique(array_filter($results, fn (string $line) => ! str_starts_with($line, 'GEN-'))), ['closed', 'PeriodClosed', 'InvalidPeriodTransition']))->toBe([])
        ->and(JournalEntry::query()->count())->toBe($posted)
        ->and(DB::table('acc_audit_events')->where('event', 'entry.posted')->where('id', '>', $closedAt)->count())->toBe(0)
        ->and($this->books->verifier()->problems())->toBe([]);
});

it('lets several entities post at the same time', function (string $task, int $entriesPerAttempt) {
    $entities = ['ACME', 'BETA', 'GAMMA', 'DELTA'];
    $books = [$this->books, ...array_map(Books::open(...), array_slice($entities, 1))];

    $results = race(array_fill(0, 8, $task), 15, $entities);

    expect(array_values(array_filter($results, fn (string $line) => ! str_starts_with($line, 'GEN-'))))->toBe([]);

    foreach ($books as $book) {
        expect(JournalEntry::query()->where('entity_id', $book->entity->id)->posted()->count())->toBe(30 * $entriesPerAttempt)
            ->and($book->verifier()->problems())->toBe([]);
    }
})->with([['post', 1], ['post_and_reverse', 2]]);
