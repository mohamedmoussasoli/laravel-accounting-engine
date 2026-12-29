<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Finance\Loans\LoanTerms;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Supplier;
use MohamedMoussaSoli\Accounting\Tests\Support\WorkOrder;

it('follows a factory from raw materials to the income statement', function () {
    $books = Books::open();
    $books->features()->enable('loans');
    $books->features()->enable('taxes');
    $books->rules()->apply('factory');
    $books->rules()->apply('payroll');
    $books->dimensions()->create('cost_center', 'Product line');
    $books->dimensions()->addValue('cost_center', 'SHIRTS', 'Shirts');
    $books->taxes()->create('VAT14', 'VAT 14%', '14', '2027-01-01');
    $books->rates()->set('USD', 'EGP', '50', '2027-01-03');
    $books->rates()->set('USD', 'EGP', '52', '2027-01-31');

    $record = function (string $event, string $on, array $amounts, ?string $line = null) use ($books) {
        $order = WorkOrder::query()->create(['amounts' => [$event => $amounts], 'days' => [$event => $on], 'cost_center' => $line]);
        $entry = $books->record($order, $event);
        // Sending the same document again changes nothing.
        expect($books->record($order, $event)->id)->toBe($entry->id);
    };
    $balances = fn (string ...$codes) => array_map(fn (string $code) => $books->balance($code, '2027-01-31')->base->amount(), $codes);

    // Money, a machine for the workshop and a loan.
    $books->moneyAccounts()->openBank('main_bank');
    $books->journal()->on('2027-01-01')->debit('main_bank', egp('500000'))->credit('capital', egp('500000'))->post();
    $books->assets()->acquire('Loom', egp('120000'))->on('2027-01-01')->straightLine(60)->accounts(expense: 'manufacturing_overhead')->payFrom('main_bank');
    $books->loans()->borrow('Bank loan', egp('100000'), LoanTerms::bullet('12', 12))->on('2027-01-01')->through('main_bank');

    // Cotton from abroad and buttons from around the corner arrive before their bills.
    $mill = Supplier::query()->create(['name' => 'Mill']);
    $shop = Supplier::query()->create(['name' => 'Shop']);
    $record('factory.materials_received', '2027-01-03', ['materials' => '100000', 'supplies' => '4000']);
    $cotton = $books->documents()->bill($mill, 'USD')->on('2027-01-03')->reference('M-1')->line('Cotton', '2000', account: 'goods_received')->issue();
    $books->documents()->bill($shop)->on('2027-01-04')->reference('S-1')->line('Buttons', '4000', account: 'goods_received')->issue();
    expect($balances('1310', '1340', '2160'))->toBe(['100000.00', '4000.00', '0.00']);

    // The order takes materials and gives some back.
    $record('factory.materials_issued', '2027-01-05', ['materials' => '60000', 'supplies' => '3000']);
    $record('factory.materials_returned', '2027-01-08', ['materials' => '5000', 'supplies' => '0']);
    expect($balances('1310', '1320'))->toBe(['45000.00', '58000.00']);

    // The month ends with wages, power and the depreciation of the machine.
    $record('payroll.accrued', '2027-01-31', ['administration' => '20000', 'production' => '30000', 'employer_insurance' => '6000', 'net' => '38000', 'tax' => '5000', 'employee_insurance' => '7000']);
    $record('payroll.paid', '2027-01-31', ['net' => '38000']);
    $books->documents()->bill($shop)->on('2027-01-31')->reference('S-2')->line('Power', '3000', account: 'manufacturing_overhead')->issue();
    $books->assets()->depreciate('2027-01-31');
    $books->loans()->accrue('2027-01-31');

    // The order takes its part of them, and is finished.
    $record('factory.costs_absorbed', '2027-01-31', ['labour' => '28000', 'overhead' => '4500']);
    $record('factory.completed', '2027-01-31', ['cost' => '85000']);
    $record('factory.scrapped', '2027-01-31', ['cost' => '1500']);
    $record('factory.order_closed', '2027-01-31', ['unfavourable' => '1000', 'favourable' => '0']);
    expect($balances('1320', '1330', '5110', '5120'))->toBe(['3000.00', '85000.00', '2500.00', '2500.00']);

    // 800 of the 1000 shirts are sold.
    $customer = Customer::query()->create(['name' => 'Ali']);
    $record('factory.delivered', '2027-01-31', ['cost' => '68000'], 'SHIRTS');
    $invoice = $books->documents()->invoice($customer)->on('2027-01-31')->line('Shirts', '150', '800', taxes: ['VAT14'], dimensions: ['cost_center' => 'SHIRTS'])->issue();
    $books->payments()->receive($customer, egp('100000'))->on('2027-01-31')->through('main_bank')->against($invoice)->post();
    $books->payments()->pay($mill, egp('52000'))->on('2027-01-31')->through('main_bank')->against($cotton, usd('1000'), egp('52000'))->post();
    $books->revaluation()->post('2027-01-31');

    $reports = $books->reports();
    $income = $books->incomeStatement('2027-01-01', '2027-01-31');
    $totals = array_combine(array_column($income->sections, 'key'), array_map(fn ($section) => $section->total->amount(), $income->sections));

    // Cost of sales is 68000 of shirts, 2500 of waste and 2500 that no order absorbed.
    // Finance costs are 1000 of interest, and 2000 twice for dollars that went up.
    expect($totals)->toBe([
        'sales' => '120000.00',
        'cost_of_sales' => '-73000.00',
        'gross_profit' => '47000.00',
        'operating_expenses' => '-26000.00',
        'operating_profit' => '21000.00',
        'other_income' => '0.00',
        'finance_costs' => '-5000.00',
        'profit_before_tax' => '16000.00',
        'income_tax' => '0.00',
    ])->and($income->netProfit->amount())->toBe('16000.00');

    $sheet = $reports->balanceSheet('2027-01-31');
    expect($sheet->isBalanced())->toBeTrue()
        ->and($sheet->assets->total->amount())->toBe('710800.00')
        ->and($sheet->liabilities->total->amount())->toBe('194800.00')
        ->and($sheet->totalEquity()->amount())->toBe('516000.00')
        ->and($balances('1110', '1201', '1310', '1340', '1320', '1330', '1501', '1590'))->toBe(['490000.00', '36800.00', '45000.00', '1000.00', '3000.00', '17000.00', '120000.00', '2000.00'])
        ->and($balances('2101', '2130', '2140', '2160', '2201', '2220', '2230', '2301'))->toBe(['59000.00', '1000.00', '0.00', '0.00', '16800.00', '5000.00', '13000.00', '100000.00']);

    $flow = $reports->cashFlow('2027-01-01', '2027-01-31');
    expect([$flow->operating->total->amount(), $flow->investing->total->amount(), $flow->financing->total->amount(), $flow->closing->amount()])->toBe(['10000.00', '-120000.00', '600000.00', '490000.00']);

    $line = $reports->dimensionSummary('cost_center', '2027-01-01', '2027-01-31')->rows[0];
    expect([$line->revenue->amount(), $line->expense->amount()])->toBe(['120000.00', '68000.00']);

    $exchange = $reports->exchangeDifferences('2027-01-01', '2027-01-31');
    expect(array_map(strval(...), $exchange->rows['USD']))->toBe(['realized' => '-2000.00 EGP', 'unrealized' => '-2000.00 EGP', 'rounding' => '0.00 EGP']);

    // The year is closed, and says the same about January.
    $books->yearEnd()->close($books->periods()->on('2027-01-01')->fiscalYear()->first());
    expect($books->incomeStatement('2027-01-01', '2027-01-31')->toArray())->toBe($income->toArray())
        ->and($reports->balanceSheet('2027-12-31')->currentEarnings->amount())->toBe('0.00')
        ->and($books->verifier()->problems())->toBe([]);
});
