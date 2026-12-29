<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Reporting\ExchangeDifferences;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $this->post = fn (string $on, string $debit, string $credit, string $amount) => $this->books->journal()->on($on)->debit($debit, egp($amount))->credit($credit, egp($amount))->post();
    $this->equity = fn (string $from, string $to) => $this->books->reports()->changesInEquity($from, $to);
    $this->exchange = fn (string $from = '2027-01-01', string $to = '2027-01-31'): ExchangeDifferences => $this->books->reports()->exchangeDifferences($from, $to);
});

it('shows what profit and owners did to the equity', function () {
    ($this->post)('2027-01-01', 'main_cash', 'capital', '1000');
    ($this->post)('2027-01-10', 'main_cash', 'sales_revenue', '70');
    ($this->post)('2027-02-10', 'main_cash', 'sales_revenue', '30');
    ($this->post)('2027-02-11', 'retained_earnings', 'main_cash', '20');
    ($this->post)('2027-02-12', 'main_cash', 'capital', '500');
    $report = ($this->equity)('2027-02-01', '2027-02-28');

    expect($report->toArray())->toBe([
        'currency' => 'EGP', 'from' => '2027-02-01', 'to' => '2027-02-28',
        'rows' => [
            ['code' => '3101', 'name' => 'Capital', 'opening' => '1000.00', 'profit' => '0.00', 'other' => '500.00', 'closing' => '1500.00'],
            ['code' => '3201', 'name' => 'Retained earnings', 'opening' => '70.00', 'profit' => '30.00', 'other' => '-20.00', 'closing' => '80.00'],
        ],
        'total' => ['opening' => '1070.00', 'profit' => '30.00', 'other' => '480.00', 'closing' => '1580.00'],
    ])
        ->and($report->total()->closing->equals($this->books->reports()->balanceSheet('2027-02-28')->totalEquity()))->toBeTrue()
        ->and(json_encode($report))->toBe(json_encode($report->toArray()))
        ->and($report->toCsv())->toBe("code,name,opening,profit,other,closing\n3101,Capital,1000.00,0.00,500.00,1500.00\n3201,\"Retained earnings\",70.00,30.00,-20.00,80.00\n,Total,1070.00,30.00,480.00,1580.00\n");
});

it('has nothing to show for books without equity', function () {
    expect(($this->equity)('2027-01-01', '2027-01-31')->rows)->toBe([]);
});

it('shows the same equity after the year is closed, and nothing twice in the next one', function () {
    ($this->post)('2027-01-10', 'main_cash', 'sales_revenue', '70');
    $before = ($this->equity)('2027-01-01', '2027-12-31')->toArray();
    $this->books->yearEnd()->close($this->books->periods()->on('2027-01-01')->fiscalYear()->first());
    $this->books->periods()->createYear('2028-01-01');

    expect(($this->equity)('2027-01-01', '2027-12-31')->toArray())->toBe($before)
        ->and(($this->equity)('2028-01-01', '2028-12-31')->toArray()['total'])->toBe(['opening' => '70.00', 'profit' => '0.00', 'other' => '0.00', 'closing' => '70.00']);
});

it('shows exchange differences of every currency', function () {
    foreach (['USD' => '50', 'EUR' => '60'] as $currency => $rate) {
        $this->books->rates()->set($currency, 'EGP', $rate, '2027-01-01');
        $this->books->journal()->on('2027-01-01')->debit('main_bank', Money::of('100', $currency))->credit('capital', Money::of('100', $currency))->post();
    }
    $this->books->rates()->set('USD', 'EGP', '51', '2027-01-31');
    $this->books->rates()->set('EUR', 'EGP', '57', '2027-01-31');
    $this->books->revaluation()->post('2027-01-31');

    // 20 of the dollars are sold.
    $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('1030'))->credit('main_bank', usd('20'), rate: '50')->credit('fx_gain_realized', egp('30'))->post();
    // Two currencies at once: nobody can say which of them it was.
    $this->books->journal()->on('2027-01-16')->debit('main_bank', Money::of('10', 'EUR'), rate: '60')->debit('fx_loss_realized', egp('5'))->credit('main_bank', usd('12.10'), rate: '50')->post();
    $report = ($this->exchange)();

    expect(array_map(fn (array $row) => array_map(fn (Money $money) => $money->amount(), $row), $report->rows))->toBe([
        'EUR' => ['realized' => '0.00', 'unrealized' => '-300.00', 'rounding' => '0.00'],
        'USD' => ['realized' => '30.00', 'unrealized' => '100.00', 'rounding' => '0.00'],
        'mixed' => ['realized' => '-5.00', 'unrealized' => '0.00', 'rounding' => '0.00'],
    ])
        ->and($report->toCsv())->toBe("currency,realized,unrealized,rounding\nEUR,0.00,-300.00,0.00\nUSD,30.00,100.00,0.00\nmixed,-5.00,0.00,0.00\nTotal,25.00,-200.00,0.00\n")
        ->and(json_encode($report))->toBe(json_encode($report->toArray()))
        ->and($report->toArray()['totals'])->toBe(['realized' => '25.00', 'unrealized' => '-200.00', 'rounding' => '0.00'])
        // The day after takes the unrealized ones back.
        ->and(($this->exchange)('2027-02-01', '2027-02-28')->totals()['unrealized']->amount())->toBe('200.00');

    $this->books->yearEnd()->close($this->books->periods()->on('2027-01-01')->fiscalYear()->first());
    expect(($this->exchange)()->toArray())->toBe($report->toArray());
});

it('has no exchange differences without the roles for them', function () {
    $books = Accounting::createEntity('BARE', 'Bare', 'EGP');
    $books->accounts()->create('1100', 'Cash', AccountType::Asset);

    expect($books->reports()->exchangeDifferences('2027-01-01', '2027-01-31')->rows)->toBe([]);
});
