<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use MohamedMoussaSoli\Accounting\EntityAccounting;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Subledger\Models\Settlement;
use MohamedMoussaSoli\Accounting\Tests\ConcurrencyTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

uses(ConcurrencyTestCase::class, DatabaseMigrations::class);

beforeEach(function () {
    $this->customer = Customer::query()->create(['name' => 'Ali']);
    $this->invoice = fn (EntityAccounting $books, string $amount) => $books->journal()->on('2027-01-10')->memo('invoice')->allowControlAccounts()
        ->debit('accounts_receivable', egp($amount), $this->customer)->credit('sales_revenue', egp($amount))->post();
    $this->books = Books::open();
});

it('never collects more than an invoice, however many pay at once', function () {
    ($this->invoice)($this->books, '40');

    $results = race(['pay', 'pay_in_snapshot', 'pay', 'pay_in_snapshot', 'pay', 'pay_in_snapshot'], 10);
    $numbers = array_filter($results, fn (string $line) => str_starts_with($line, 'RCT-'));

    expect(array_unique(array_diff($results, $numbers)))->each->toBe('OpenItemNotFound')
        ->and(array_unique($numbers))->toHaveCount(40)
        ->and(Payment::query()->orderByDesc('id')->value('number'))->toBe('RCT-2027-000040')
        ->and($this->books->balance('1201')->base->isZero())->toBeTrue()
        ->and($this->books->openItems()->of($this->customer))->toHaveCount(0)
        ->and($this->books->verifier()->problems())->toBe([]);
});

it('takes a retried payment once and voids it once', function () {
    ($this->invoice)($this->books, '40');

    expect(array_unique(race(array_fill(0, 8, 'pay_same_key'), 3)))->toBe(['RCT-2027-000001'])
        ->and(array_count_values(race(array_fill(0, 8, 'void'), 1)))->toEqual(['RCT-2027-000001' => 1, 'PaymentVoided' => 7])
        ->and(Settlement::query()->active()->count())->toBe(1)
        ->and($this->books->balance('1201')->base->amount())->toBe('40.00')
        ->and($this->books->verifier()->problems())->toBe([]);
});

it('lets several entities collect at the same time', function () {
    $entities = ['ACME', 'BETA', 'GAMMA', 'DELTA'];
    $books = [$this->books, ...array_map(Books::open(...), array_slice($entities, 1))];
    array_map(fn (EntityAccounting $book) => ($this->invoice)($book, '100'), $books);

    $results = race(array_fill(0, 8, 'pay'), 12, $entities);
    expect(array_values(array_filter($results, fn (string $line) => ! str_starts_with($line, 'RCT-'))))->toBe([]);

    foreach ($books as $book) {
        expect($book->balance('1201')->base->amount())->toBe('76.00')->and($book->verifier()->problems())->toBe([]);
    }
});
