<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Tests\ConcurrencyTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

uses(ConcurrencyTestCase::class, DatabaseMigrations::class);

beforeEach(function () {
    $this->customer = Customer::query()->create(['name' => 'Ali']);
    $this->books = Books::open();
});

it('enters a supplier bill once', function () {
    $results = array_count_values(race(array_fill(0, 8, 'same_bill'), 3));

    expect($results)->toEqual(['BILL-2027-000001' => 1, 'DuplicateReference' => 23])
        ->and($this->books->verifier()->problems())->toBe([]);
});

it('never credits more than the invoice', function () {
    $invoice = $this->books->documents()->invoice($this->customer)->on('2027-01-10')->line('A', '20')->issue();
    $results = array_count_values(array_map(fn (string $line) => substr($line, 0, 7), race(array_fill(0, 6, 'credit'), 6)));

    expect($results)->toEqual(['CN-2027' => 20, 'Invalid' => 16])
        ->and($invoice->refresh()->credited)->toBe(2000)
        ->and($this->books->balance('1201')->base->isZero())->toBeTrue()
        ->and($this->books->verifier()->problems())->toBe([]);
});

it('lets several entities issue at the same time', function () {
    $entities = ['ACME', 'BETA', 'GAMMA', 'DELTA'];
    $books = [$this->books, ...array_map(Books::open(...), array_slice($entities, 1))];

    expect(array_values(array_filter(race(array_fill(0, 8, 'invoice'), 12, $entities), fn (string $line) => ! str_starts_with($line, 'INV-'))))->toBe([]);

    foreach ($books as $book) {
        expect(Document::query()->where('entity_id', $book->entity->id)->count())->toBe(24)->and($book->verifier()->problems())->toBe([]);
    }
});
