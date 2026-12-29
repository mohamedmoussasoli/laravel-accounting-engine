<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use MohamedMoussaSoli\Accounting\Finance\Banking\StatementRow;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\Reconciliation;
use MohamedMoussaSoli\Accounting\Finance\Models\Transfer;
use MohamedMoussaSoli\Accounting\Tests\ConcurrencyTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

uses(ConcurrencyTestCase::class, DatabaseMigrations::class);

beforeEach(function () {
    $this->customer = Customer::query()->create(['name' => 'Ali']);
    $this->books = Books::open();
    $this->books->moneyAccounts()->openCash('main_cash');
    $this->books->moneyAccounts()->openBank('main_bank');
    $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('40'))->credit('capital', egp('40'))->post();
});

afterEach(function () {
    if (isset($this->books)) {
        expect($this->books->verifier()->problems())->toBe([]);
    }
});

it('never takes more cash than there is, however many spend at once', function () {
    $results = race(['spend', 'spend_in_snapshot', 'spend', 'spend_in_snapshot', 'spend', 'spend_in_snapshot'], 10);

    expect(array_count_values($results))->toEqual(['posted' => 40, 'InsufficientFunds' => 20])
        ->and($this->books->moneyAccounts()->balance('main_cash')->isZero())->toBeTrue();
});

it('makes a retried transfer once', function () {
    expect(array_unique(race(array_fill(0, 8, 'transfer_same_key'), 3)))->toBe(['TRF-2027-000001'])
        ->and(Transfer::query()->count())->toBe(1);
});

it('enters a cheque once and pays it once', function () {
    expect(array_count_values(race(array_fill(0, 8, 'same_cheque'), 1)))->toEqual(['received' => 1, 'InvalidCheque' => 7])
        ->and(array_count_values(race(array_fill(0, 8, 'collect'), 1)))->toEqual(['collected' => 1, 'InvalidCheque' => 7])
        ->and($this->books->moneyAccounts()->balance('main_bank')->amount())->toBe('1.00')
        ->and(array_count_values(race(array_fill(0, 8, 'bounce'), 1)))->toEqual(['bounced' => 1, 'InvalidCheque' => 7])
        ->and($this->books->moneyAccounts()->balance('main_bank')->isZero())->toBeTrue()
        ->and(Cheque::query()->count())->toBe(1);
});

it('never settles more than a custody', function () {
    $custody = $this->books->custodies()->give($this->customer, egp('10'))->from('main_cash')->on('2027-01-20')->post();
    $results = race(array_fill(0, 6, 'settle_custody'), 4);

    expect(array_filter($results, fn (string $line) => str_starts_with($line, 'CSS-')))->toHaveCount(10)
        ->and(array_count_values($results)['OverSettlement'])->toBe(14)
        ->and($this->books->custodies()->outstanding($custody)->isZero())->toBeTrue();
});

it('matches a line of the bank once', function () {
    $this->books->bankReconciliation()->import($this->books->transfers()->send(egp('5'))->from('main_cash')->to('main_bank')->on('2027-01-20')->post()->to, '2027-01-01', '2027-01-31', egp('0'), egp('5'), [new StatementRow('2027-01-20', egp('5'))]);

    expect(array_count_values(race(array_fill(0, 8, 'auto_match'), 1)))->toEqual(['matched 1' => 1, 'matched 0' => 7])
        ->and(Reconciliation::query()->count())->toBe(1);
});
