<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Closing\Frequency;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Finance\Liquidity\ExpectedMoney;
use MohamedMoussaSoli\Accounting\Finance\Liquidity\LiquidityForecast;
use MohamedMoussaSoli\Accounting\Finance\Liquidity\LiquidityPeriod;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanTerms;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Supplier;

beforeEach(function () {
    $this->books = Books::open();
    $this->books->features()->enable('loans');
    $this->books->moneyAccounts()->openBank('main_bank');
    $this->ali = Customer::query()->create(['name' => 'Ali']);
    $this->mill = Supplier::query()->create(['name' => 'Mill']);
    $this->books->journal()->on('2027-01-01')->debit('main_bank', egp('1000'))->credit('capital', egp('1000'))->post();

    $this->owes = fn (string $amount, string $due, string $reference = 'INV') => $this->books->journal()->on('2027-01-02')
        ->debit('accounts_receivable', egp($amount), party: $this->ali, dueOn: $due, reference: $reference)->credit('sales_revenue', egp($amount))->allowControlAccounts()->post();
    $this->owed = fn (string $amount, string $due) => $this->books->journal()->on('2027-01-02')
        ->debit('inventory', egp($amount))->credit('accounts_payable', egp($amount), party: $this->mill, dueOn: $due, reference: 'BILL')->allowControlAccounts()->post();
    $this->forecast = fn (string $until = '2027-01-31', Frequency $by = Frequency::Weekly): LiquidityForecast => $this->books->liquidity()->forecast($until, $by, '2027-01-10');
    $this->expected = fn (LiquidityForecast $forecast) => array_merge(...array_map(
        fn (LiquidityPeriod $period) => array_map(fn (ExpectedMoney $money) => [$money->source->value, $money->name, $money->dueOn->format('Y-m-d'), (string) $money->value], $period->expected),
        $forecast->periods,
    ));
    $this->closings = fn (LiquidityForecast $forecast) => array_map(fn (LiquidityPeriod $period) => $period->closing()->amount(), $forecast->periods);
});

it('puts invoices and bills in the week they are due', function () {
    ($this->owes)('300', '2027-01-16');
    ($this->owes)('50', '2027-01-17');
    ($this->owed)('1500', '2027-01-18');
    ($this->owes)('400', '2027-01-31');
    ($this->owes)('999', '2027-02-01');
    $forecast = ($this->forecast)();

    expect(array_map(fn (LiquidityPeriod $period) => [$period->from->format('m-d'), $period->to->format('m-d'), $period->opening->amount(), $period->in()->amount(), $period->out()->amount(), $period->closing()->amount()], $forecast->periods))->toBe([
        ['01-10', '01-16', '1000.00', '300.00', '0.00', '1300.00'],
        ['01-17', '01-23', '1300.00', '50.00', '1500.00', '-150.00'],
        ['01-24', '01-30', '-150.00', '0.00', '0.00', '-150.00'],
        ['01-31', '01-31', '-150.00', '400.00', '0.00', '250.00'],
    ])
        ->and($forecast->shortage())->toBe($forecast->periods[1])
        ->and($this->books->liquidity()->forecast('2027-01-16', on: '2027-01-10')->shortage())->toBeNull();
});

it('expects what is overdue at once, less what was paid on account', function () {
    ($this->owes)('300', '2027-01-05');
    $this->books->journal()->on('2027-01-06')->debit('main_bank', egp('80'))->credit('accounts_receivable', egp('80'), party: $this->ali)->allowControlAccounts()->post();
    $this->books->journal()->on('2027-01-06')->debit('supplier_advances', egp('30'), party: $this->mill)->credit('main_bank', egp('30'))->allowControlAccounts()->post();

    expect(($this->closings)(($this->forecast)('2027-01-16')))->toBe(['1270.00']);
});

it('expects cheques on their day, once', function () {
    $invoice = $this->books->documents()->invoice($this->ali)->on('2027-01-02')->dueOn('2027-01-12')->line('A', '500')->issue();
    $this->books->cheques()->receive($this->ali, egp('500'))->number('77')->on('2027-01-03')->due('2027-01-25')->against($invoice)->post();
    $this->books->cheques()->issue($this->mill, egp('200'))->number('88')->from('main_bank')->on('2027-01-03')->due('2027-01-20')->post();

    expect(array_values(array_filter(($this->expected)(($this->forecast)()), fn (array $money) => $money[0] !== 'payables')))
        ->toBe([['cheques', '88', '2027-01-20', '-200.00 EGP'], ['cheques', '77', '2027-01-25', '500.00 EGP']]);
});

it('expects the installments of loans', function () {
    $this->books->loans()->borrow('Bank', egp('1000'), LoanTerms::bullet('12', 2))->on('2027-01-01')->through('main_bank');
    $this->books->loans()->lend('Sister', egp('100'), LoanTerms::bullet('12', 1, firstDueOn: '2027-02-15'))->on('2027-01-01')->through('main_bank');

    expect(array_slice(($this->expected)(($this->forecast)('2027-03-01', Frequency::Monthly)), 0, 1))->toBe([['loans', 'Bank', '2027-02-01', '-10.00 EGP']])
        ->and(array_column(($this->expected)(($this->forecast)('2027-03-01', Frequency::Monthly)), 1))->toBe(['Bank', 'Sister', 'Bank']);
});

it('expects recurring entries that move money', function () {
    $recurring = $this->books->recurring();
    $entry = fn (string $debit, string $credit, string $on, string $amount = '10') => $this->books->journal()->on($on)->debit($debit, egp($amount))->credit($credit, egp($amount));
    $recurring->create('Rent', $entry('rent_expense', 'main_bank', '2027-01-31'));
    $recurring->create('Card', $entry('main_bank', 'service_revenue', '2027-01-12'), Frequency::Weekly, times: 2);
    $recurring->create('Accrual', $entry('rent_expense', 'accrued_expenses', '2027-01-12'));
    $recurring->pause($recurring->create('Paused', $entry('rent_expense', 'main_bank', '2027-01-12')));
    $recurring->create('Around', $this->books->journal()->on('2027-01-12')->debit($this->books->account('1110'), egp('5'))->credit('main_bank', egp('5')));

    expect(($this->expected)(($this->forecast)('2027-03-15', Frequency::Monthly)))->toBe([
        ['recurring', 'Card', '2027-01-12', '10.00 EGP'],
        ['recurring', 'Card', '2027-01-19', '10.00 EGP'],
        ['recurring', 'Rent', '2027-01-31', '-10.00 EGP'],
        ['recurring', 'Rent', '2027-02-28', '-10.00 EGP'],
    ]);

    $recurring->run('2027-01-31');
    expect(array_column(($this->expected)(($this->forecast)('2027-03-15')), 2))->toBe(['2027-02-28']);
});

it('values foreign money at the rate of the first day', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-02');
    $this->books->journal()->on('2027-01-02')->debit('accounts_receivable', usd('10'), party: $this->ali, dueOn: '2027-01-12')->credit('sales_revenue', usd('10'))->allowControlAccounts()->post();
    expect(fn () => ($this->forecast)())->toThrow(ExchangeRateNotFound::class);

    $this->books->rates()->set('USD', 'EGP', '51', '2027-01-10');
    expect(($this->closings)(($this->forecast)('2027-01-16')))->toBe(['1510.00']);
});

it('has periods of every length', function (Frequency $by, string $until, int $periods, string $lastDay) {
    $forecast = ($this->forecast)($until, $by);

    expect($forecast->periods)->toHaveCount($periods)->and($forecast->periods[$periods - 1]->from->format('Y-m-d'))->toBe($lastDay);
})->with([
    [Frequency::Daily, '2027-01-12', 3, '2027-01-12'],
    [Frequency::Monthly, '2027-03-09', 2, '2027-02-10'],
    [Frequency::Monthly, '2027-03-10', 3, '2027-03-10'],
    [Frequency::Yearly, '2028-01-31', 2, '2028-01-10'],
    [Frequency::Daily, '2028-02-13', 400, '2028-02-13'],
]);

it('starts today, and refuses days that make no sense', function () {
    $this->travelTo('2027-01-10 15:00');
    expect($this->books->liquidity()->forecast('2027-01-31')->toArray())->toBe(($this->forecast)()->toArray())
        ->and(fn () => $this->books->liquidity()->forecast('2027-01-09'))->toThrow(InvalidDate::class, 'cannot start after it ends')
        ->and(fn () => ($this->forecast)('2028-02-14', Frequency::Daily))->toThrow(InvalidDate::class, 'A forecast has at most 400 periods. Make them longer.');
});

it('writes itself out', function () {
    ($this->owes)('300', '2027-01-16', 'INV-1');
    $forecast = ($this->forecast)('2027-01-16');

    expect($forecast->toArray())->toBe(['currency' => 'EGP', 'on' => '2027-01-10', 'opening' => '1000.00', 'periods' => [[
        'from' => '2027-01-10', 'to' => '2027-01-16', 'in' => '300.00', 'out' => '0.00', 'closing' => '1300.00',
        'expected' => [['source' => 'receivables', 'name' => 'INV-1', 'due_on' => '2027-01-16', 'amount' => '300.00', 'currency' => 'EGP', 'value' => '300.00']],
    ]]])
        ->and(json_encode($forecast))->toBe(json_encode($forecast->toArray()))
        ->and($forecast->toCsv())->toBe("from,to,opening,in,out,closing\n2027-01-10,2027-01-16,1000.00,300.00,0.00,1300.00\n");
});

it('is empty for books that have nothing yet', function () {
    $bare = Accounting::createEntity('BARE', 'Bare', 'EGP');

    expect($bare->liquidity()->forecast('2027-01-16', on: '2027-01-10')->toArray()['periods'][0]['expected'])->toBe([]);
});
