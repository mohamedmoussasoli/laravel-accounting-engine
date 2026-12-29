<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReportLayout;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanTerms;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Reporting\CashFlow;
use MohamedMoussaSoli\Accounting\Reporting\StatementRow;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $this->post = fn (string $on, string $debit, string $credit, string|Money $amount) => $this->books->journal()->on($on)
        ->debit($debit, $amount instanceof Money ? $amount : egp($amount))->credit($credit, $amount instanceof Money ? $amount : egp($amount))->post();
    $this->flow = function (string $from = '2027-01-01', string $to = '2027-01-31'): CashFlow {
        $flow = $this->books->reports()->cashFlow($from, $to);
        // Whatever the sections say, they explain the change of the money.
        expect($flow->change()->amount())->toBe($flow->closing->minus($flow->opening)->amount())
            ->and($flow->profit->amount())->toBe($this->books->incomeStatement($from, $to)->netProfit->amount());

        return $flow;
    };
    $this->sections = fn (CashFlow $flow) => [$flow->operating->total->amount(), $flow->investing->total->amount(), $flow->financing->total->amount(), $flow->exchange->amount()];
    $this->rows = fn (array $rows) => array_combine(array_map(fn (StatementRow $row) => $row->account->code, $rows), array_map(fn (StatementRow $row) => $row->amount->amount(), $rows));
});

it('starts from the profit and explains the change of the money', function () {
    ($this->post)('2027-01-01', 'main_bank', 'capital', '1000');
    ($this->post)('2027-01-05', 'inventory', 'main_bank', '300');
    ($this->post)('2027-01-06', 'main_cash', 'sales_revenue', '500');
    ($this->post)('2027-01-06', 'cost_of_goods_sold', 'inventory', '200');
    ($this->post)('2027-01-07', 'rent_expense', 'accrued_expenses', '50');
    ($this->post)('2027-01-08', 'main_bank', 'main_cash', '100');
    $flow = ($this->flow)();

    expect(($this->sections)($flow))->toBe(['200.00', '0.00', '1000.00', '0.00'])
        ->and($flow->profit->amount())->toBe('250.00')
        ->and(($this->rows)($flow->operating->rows))->toBe(['1301' => '-100.00', '2130' => '50.00'])
        ->and(($this->rows)($flow->financing->rows))->toBe(['3101' => '1000.00'])
        ->and([$flow->opening->amount(), $flow->closing->amount()])->toBe(['0.00', '1200.00'])
        ->and(($this->flow)('2027-02-01', '2027-02-28')->opening->amount())->toBe('1200.00');
});

it('takes depreciation and the sale of an asset out of the profit', function () {
    $machine = $this->books->assets()->acquire('Machine', egp('1200'))->on('2027-01-01')->straightLine(12)->payFrom('main_bank');
    $this->books->assets()->sell($machine, egp('1300'), '2027-01-31', 'main_bank');
    $flow = ($this->flow)();

    // Bought for 1200 and sold for 1300, whatever the books made of it.
    expect($flow->profit->amount())->toBe('100.00')->and(($this->sections)($flow))->toBe(['0.00', '100.00', '0.00', '0.00']);
});

it('knows depreciation by where it adds up, whatever it is charged to', function () {
    $this->books->accounts()->create('1595', 'Depreciation of cars', AccountType::Asset, parent: '1500');
    config(['accounting.reports.cash_flow.depreciation' => ['1500']]);
    $assets = $this->books->assets();
    $assets->acquire('Loom', egp('1200'))->on('2027-01-01')->straightLine(12)->accounts(expense: 'manufacturing_overhead')->payFrom('main_bank');
    $assets->acquire('Car', egp('600'))->on('2027-01-01')->straightLine(12)->accounts(depreciation: $this->books->account('1595'))->payFrom('main_bank');
    $assets->depreciate('2027-01-31');
    // Other overhead stays where it is.
    ($this->post)('2027-01-05', 'manufacturing_overhead', 'main_bank', '30');

    expect(($this->sections)(($this->flow)()))->toBe(['-30.00', '-1800.00', '0.00', '0.00']);
});

it('does not mistake a revaluation for money', function () {
    $building = $this->books->assets()->acquire('Building', egp('1000'))->on('2027-01-01')->payFrom('main_bank');
    $this->books->assets()->revalue($building, egp('1500'), '2027-01-10');
    expect(($this->sections)(($this->flow)()))->toBe(['0.00', '-1000.00', '0.00', '0.00']);

    // The surplus moves to retained earnings, which is not money of the owners.
    $this->books->assets()->sell($building, egp('1700'), '2027-02-10', 'main_bank');
    expect(($this->sections)(($this->flow)('2027-02-01', '2027-02-28')))->toBe(['0.00', '1700.00', '0.00', '0.00']);
});

it('shows loans and dividends as financing', function () {
    $this->books->features()->enable('loans');
    $this->books->moneyAccounts()->openBank('main_bank');
    $loan = $this->books->loans()->borrow('Loan', egp('1000'), LoanTerms::bullet('12', 2))->on('2027-01-01')->through('main_bank');
    $this->books->loans()->accrue('2027-01-31');
    expect(($this->sections)(($this->flow)()))->toBe(['0.00', '0.00', '1000.00', '0.00']);

    $this->books->loans()->pay($loan)->on('2027-02-01')->through('main_bank');
    ($this->post)('2027-02-02', 'retained_earnings', 'main_bank', '30');
    expect(($this->sections)(($this->flow)('2027-02-01', '2027-02-28')))->toBe(['-10.00', '0.00', '-30.00', '0.00']);
});

it('sets exchange differences apart that brought no money', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-01');
    $this->books->rates()->set('USD', 'EGP', '53', '2027-01-31');
    ($this->post)('2027-01-01', 'main_bank', 'loans_payable', usd('100'));
    ($this->post)('2027-01-02', 'main_cash', 'service_revenue', usd('10'));
    $this->books->revaluation()->post('2027-01-31');
    $flow = ($this->flow)();

    // The 330 of the money are apart, and the 300 of the loan are nowhere.
    expect(($this->sections)($flow))->toBe(['500.00', '0.00', '5000.00', '330.00'])->and($flow->profit->amount())->toBe('530.00');

    // The reversal on the next day takes them back.
    expect(($this->sections)(($this->flow)('2027-02-01', '2027-02-28')))->toBe(['0.00', '0.00', '0.00', '-330.00']);
});

it('is the same after the year is closed', function () {
    ($this->post)('2027-01-05', 'main_cash', 'sales_revenue', '500');
    $before = ($this->flow)('2027-01-01', '2027-12-31')->toArray();
    $this->books->yearEnd()->close($this->books->periods()->on('2027-01-01')->fiscalYear()->first());

    expect(($this->flow)('2027-01-01', '2027-12-31')->toArray())->toBe($before);
});

it('puts accounts where the layout says, the nearest one first', function () {
    config(['accounting.reports.cash_flow' => ['cash' => ['1101', '1110', '9999'], 'investing' => ['1300', '3101'], 'financing' => ['3000', '1310'], 'not_operating' => ['financing' => ['5300']], 'depreciation' => []]]);
    ($this->post)('2027-01-01', 'main_cash', 'capital', '10');
    ($this->post)('2027-01-01', 'main_cash', 'owner_current', '20');
    ($this->post)('2027-01-01', 'inventory', 'main_cash', '3');
    ($this->post)('2027-01-01', 'raw_materials', 'main_cash', '4');
    ($this->post)('2027-01-01', 'bank_charges', 'main_cash', '1');
    ($this->post)('2027-01-01', 'petty_cash', 'main_cash', '2');

    expect(($this->sections)(($this->flow)()))->toBe(['-2.00', '7.00', '15.00', '0.00']);
});

it('refuses a layout that makes no sense', function (array $layout, string $message) {
    config(['accounting.reports.cash_flow' => $layout + ['cash' => ['1100'], 'investing' => [], 'financing' => [], 'not_operating' => [], 'depreciation' => []]]);

    expect(fn () => $this->books->reports()->cashFlow('2027-01-01', '2027-01-31'))->toThrow(InvalidReportLayout::class, $message);
})->with([
    'twice' => [['investing' => ['1500'], 'financing' => ['1500']], 'Account [1500] is in two sections of the cash flow statement.'],
    'expense as balance' => [['investing' => ['5260']], 'Account [5260] is in the wrong part of the cash flow layout'],
    'balance as expense' => [['not_operating' => ['investing' => ['1500']]], 'Account [1500] is in the wrong part of the cash flow layout'],
]);

it('works with a chart that has no roles', function () {
    $books = Accounting::createEntity('BARE', 'Bare', 'EGP');
    $cash = $books->accounts()->create('1100', 'Cash', AccountType::Asset);
    $sales = $books->accounts()->create('4000', 'Sales', AccountType::Revenue);
    $books->periods()->createYear('2027-01-01');
    $books->journal()->on('2027-01-05')->debit($cash, egp('5'))->credit($sales, egp('5'))->post();

    expect($books->reports()->cashFlow('2027-01-01', '2027-01-31')->operating->total->amount())->toBe('5.00');
});

it('writes itself out', function () {
    ($this->post)('2027-01-01', 'main_bank', 'capital', '1000');
    ($this->post)('2027-01-05', 'inventory', 'main_bank', '300');
    $flow = ($this->flow)();

    expect($flow->toCsv())->toBe(implode("\n", [
        'section,code,name,amount', '"Net profit",,,0.00', '"Operating activities",1301,Merchandise,-300.00', '"Operating activities",,,-300.00',
        '"Investing activities",,,0.00', '"Financing activities",3101,Capital,1000.00', '"Financing activities",,,1000.00',
        '"Exchange differences on cash",,,0.00', '"Change in cash",,,700.00', '"Opening cash",,,0.00', '"Closing cash",,,700.00', '',
    ]))
        ->and(json_encode($flow))->toBe(json_encode($flow->toArray()))
        ->and(array_diff_key($flow->toArray(), array_flip(['operating', 'investing', 'financing'])))->toBe([
            'currency' => 'EGP', 'from' => '2027-01-01', 'to' => '2027-01-31', 'profit' => '0.00', 'exchange_differences' => '0.00', 'change' => '700.00', 'opening' => '0.00', 'closing' => '700.00',
        ])
        ->and(fn () => $this->books->reports()->cashFlow('2027-02-01', '2027-01-31'))->toThrow(InvalidDate::class);
});
