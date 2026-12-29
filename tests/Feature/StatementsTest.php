<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntry;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReportLayout;
use MohamedMoussaSoli\Accounting\Exceptions\UnbalancedEntry;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Reporting\StatementSection;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->post = fn (string $date, string $debit, string $credit, string $amount, array $dimensions = [], bool $adjusting = false) => (
        $adjusting ? $this->books->journal()->adjusting() : $this->books->journal()
    )->on($date)->debit($debit, egp($amount), dimensions: $debit === 'main_cash' ? [] : $dimensions)
        ->credit($credit, egp($amount), dimensions: $credit === 'main_cash' ? [] : $dimensions)->post();
});

/** @return array<string, string> */
function totalsOf(array $sections): array
{
    return array_combine(array_map(fn (StatementSection $section) => $section->key, $sections), array_map(fn (StatementSection $section) => $section->total->amount(), $sections));
}

// ---- opening balances

it('opens the books and shows what is still missing', function () {
    $customer = Customer::query()->create(['name' => 'Ali']);

    $entry = $this->books->openingBalances('2027-01-01')
        ->debit('main_cash', egp('500'))
        ->debit('main_bank', usd('100'), base: egp('4850'))
        ->debit('accounts_receivable', egp('1000'), $customer)
        ->credit('capital', egp('6000'))
        ->post();

    expect($entry->type)->toBe(EntryType::Opening)
        ->and($entry->lines()->with('account')->get()->last()->only(['currency', 'credit', 'debit']))->toBe(['currency' => 'EGP', 'credit' => 35000, 'debit' => 0])
        ->and($this->books->balance('3901')->base->amount())->toBe('350.00')
        ->and($this->books->balanceSheet('2027-01-01')->isBalanced())->toBeTrue();
});

it('balances to either side, or not at all when nothing is missing', function () {
    $this->books->openingBalances('2027-01-01')->credit('capital', egp('10'))->post();
    expect($this->books->balance('3901')->base->amount())->toBe('-10.00');

    $entry = $this->books->openingBalances('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('10'))->post();
    expect($entry->lines()->count())->toBe(2)
        ->and(fn () => $this->books->openingBalances('2027-01-01')->post())->toThrow(InvalidEntry::class, 'two lines');
});

it('only balances when asked to', function () {
    $entry = fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('9'));

    expect(fn () => $entry()->post())->toThrow(UnbalancedEntry::class)
        ->and($entry()->balanceWith($this->books->account('5320'))->post()->total)->toBe(1000);
});

// ---- lines that only move the base value

it('moves only the base value of a foreign balance', function () {
    $this->books->journal()->on('2027-01-01')->debit('main_bank', usd('100'), rate: '48')->credit('capital', usd('100'), rate: '48')->post();
    $entry = $this->books->journal()->on('2027-01-31')->debit('main_bank', usd('0'), base: egp('200'))->credit('fx_gain_unrealized', egp('200'))->post();

    $balance = $this->books->balance('1110');
    expect($balance->base->amount())->toBe('5000.00')
        ->and($balance->in('USD')->amount())->toBe('100.00')
        ->and($entry->lines()->first()->exchange_rate)->toBe('0');

    $this->books->reverse($entry);
    expect($this->books->balance('1110')->base->amount())->toBe('4800.00')->and($this->books->verifier()->problems())->toBe([]);
});

it('accepts an amount that is worth nothing in the base currency', function () {
    $entry = $this->books->journal()->on('2027-01-01')
        ->debit('main_bank', usd('0.01'), base: egp('0'))->credit('main_bank', usd('0.01'), base: egp('0'))->post();

    expect($entry->total)->toBe(0)->and($this->books->verifier()->problems())->toBe([]);
});

it('refuses a line without any value', function (Closure $line) {
    expect(fn () => $line($this->books->journal()->on('2027-01-01'))->credit('capital', egp('1'))->post())->toThrow(InvalidEntry::class);
})->with([
    'nothing' => [fn ($journal) => $journal->debit('main_bank', usd('0'))],
    'two zeros' => [fn ($journal) => $journal->debit('main_bank', usd('0'), base: egp('0'))],
    'negative base' => [fn ($journal) => $journal->debit('main_bank', usd('1'), base: egp('-1'))],
    'negative amount' => [fn ($journal) => $journal->debit('main_bank', usd('-1'), base: egp('1'))],
    'base only, in the base currency' => [fn ($journal) => $journal->debit('main_cash', egp('0'), base: egp('1'))],
]);

// ---- income statement

it('builds the income statement with its subtotals', function () {
    ($this->post)('2027-01-05', 'main_cash', 'sales_revenue', '1000');
    ($this->post)('2027-01-06', 'sales_returns', 'main_cash', '100');
    ($this->post)('2027-01-07', 'cost_of_goods_sold', 'main_cash', '400');
    ($this->post)('2027-01-08', 'rent_expense', 'main_cash', '150');
    ($this->post)('2027-01-09', 'main_cash', 'other_income', '20');
    ($this->post)('2027-01-10', 'bank_charges', 'main_cash', '5');
    ($this->post)('2027-01-11', 'income_tax_expense', 'main_cash', '65');
    ($this->post)('2027-02-01', 'rent_expense', 'main_cash', '999');

    $report = $this->books->incomeStatement('2027-01-01', '2027-01-31');

    expect(totalsOf($report->sections))->toBe([
        'sales' => '900.00', 'cost_of_sales' => '-400.00', 'gross_profit' => '500.00', 'operating_expenses' => '-150.00', 'operating_profit' => '350.00',
        'other_income' => '20.00', 'finance_costs' => '-5.00', 'profit_before_tax' => '365.00', 'income_tax' => '-65.00',
    ])
        ->and($report->netProfit->amount())->toBe('300.00')
        ->and($report->section('sales')->rows)->toHaveCount(2)
        ->and($report->section('nothing'))->toBeNull()
        ->and($report->section('sales')->displayName('ar'))->toBe('صافي المبيعات')
        ->and($report->toArray()['sections'][0]['rows'][1])->toBe(['code' => '4190', 'name' => 'Sales returns', 'level' => 0, 'is_group' => false, 'amount' => '-100.00'])
        ->and(json_encode($report))->toContain('"net_profit":"300.00"')
        ->and($report->toCsv())->toContain("\"Net sales\",4101,Sales,1000.00\n")->toEndWith("\"Net profit\",,,300.00\n");
});

it('never leaves an account out', function () {
    $this->books->accounts()->create('6001', 'Odd cost', AccountType::Expense);
    $this->books->accounts()->create('7001', 'Odd income', AccountType::Revenue);
    $this->books->journal()->on('2027-01-05')->debit($this->books->account('6001'), egp('30'))->credit($this->books->account('7001'), egp('30'))->post();
    ($this->post)('2027-01-05', 'main_cash', 'sales_revenue', '7');

    $report = $this->books->incomeStatement(null, '2027-01-31');
    expect($report->section('other_revenue')->total->amount())->toBe('30.00')
        ->and($report->section('other_expenses')->total->amount())->toBe('-30.00')
        ->and($report->netProfit->amount())->toBe('7.00');

    config(['accounting.reports.income_statement' => []]);
    expect(totalsOf($this->books->incomeStatement(null, '2027-01-31')->sections))->toBe(['other_revenue' => '37.00', 'other_expenses' => '-30.00']);
});

it('refuses a layout that would count twice or make no sense', function (array $layout, string $message) {
    config(['accounting.reports.income_statement' => $layout]);
    expect(fn () => $this->books->incomeStatement(null, '2027-01-31'))->toThrow(InvalidReportLayout::class, $message);
})->with([
    'twice' => [[['key' => 'a', 'name' => [], 'accounts' => ['4101']], ['key' => 'b', 'name' => [], 'accounts' => ['4101']]], 'two sections'],
    'an asset' => [[['key' => 'a', 'name' => [], 'accounts' => ['1101']]], 'not a revenue or expense'],
    'reserved' => [[['key' => 'other_revenue', 'name' => [], 'accounts' => ['4101']]], 'reserved'],
]);

it('lets a child leave the section of its parent, and skips unknown codes', function () {
    config(['accounting.reports.income_statement' => [
        ['key' => 'costs', 'name' => ['fr' => 'Charges'], 'accounts' => ['5000', '9999']],
        ['key' => 'rent', 'name' => [], 'accounts' => ['5210']],
    ]]);
    ($this->post)('2027-01-05', 'rent_expense', 'main_cash', '10');
    ($this->post)('2027-01-05', 'bank_charges', 'main_cash', '1');
    $report = $this->books->incomeStatement(null, '2027-01-31');

    expect(totalsOf($report->sections))->toBe(['costs' => '-1.00', 'rent' => '-10.00'])
        ->and($report->section('costs')->displayName('ar'))->toBe('Charges')
        ->and($report->section('rent')->displayName())->toBe('rent');
});

// ---- balance sheet

it('balances, with profit that was not closed yet split by year', function () {
    $this->books->periods()->createYear('2028-01-01');
    ($this->post)('2027-01-01', 'main_cash', 'capital', '1000');
    ($this->post)('2027-06-01', 'main_cash', 'sales_revenue', '300');
    ($this->post)('2027-06-02', 'main_cash', 'loans_payable', '50');
    ($this->post)('2027-12-31', 'rent_expense', 'main_cash', '40', adjusting: true);
    ($this->post)('2028-01-15', 'rent_expense', 'main_cash', '25');

    $report = $this->books->balanceSheet('2028-01-31');
    expect($report->isBalanced())->toBeTrue()
        ->and($report->assets->total->amount())->toBe('1285.00')
        ->and($report->liabilities->total->amount())->toBe('50.00')
        ->and($report->equity->total->amount())->toBe('1000.00')
        ->and($report->priorEarnings->amount())->toBe('260.00')
        ->and($report->currentEarnings->amount())->toBe('-25.00')
        ->and($report->totalEquity()->amount())->toBe('1235.00')
        ->and(array_map(fn ($row) => [$row->account->code, $row->level], $report->assets->rows))->toBe([['1000', 0], ['1100', 1], ['1101', 2]])
        ->and($report->toArray()['total_equity'])->toBe('1235.00')
        ->and(json_encode($report))->toContain('"as_of":"2028-01-31"')
        ->and($report->toCsv())->toContain("Liabilities,2301,\"Bank loans\",50.00\n")->toEndWith("\"Total equity\",,,1235.00\n");

    $first = $this->books->balanceSheet('2027-12-31');
    expect($first->priorEarnings->isZero())->toBeTrue()
        ->and($first->currentEarnings->amount())->toBe('260.00')
        ->and($first->isBalanced())->toBeTrue()
        ->and($this->books->reports()->balanceSheet('2027-12-31', includeAdjusting: false)->currentEarnings->amount())->toBe('300.00')
        ->and($this->books->balanceSheet('2020-01-01')->assets->rows)->toBe([])
        ->and($this->books->balanceSheet('2020-01-01')->isBalanced())->toBeTrue();
});

// ---- cost centers

describe('dimensions', function () {
    beforeEach(function () {
        $dimensions = $this->books->dimensions();
        $dimensions->create('cost_center', 'Cost center');
        $dimensions->addValue('cost_center', 'FACTORY', 'Factory', group: true);
        $dimensions->addValue('cost_center', '100', 'Line 1', parent: 'FACTORY');
        $dimensions->addValue('cost_center', '200', 'Line 2', parent: 'FACTORY');
        $dimensions->addValue('cost_center', 'SHOP', 'Shop');
        $dimensions->addValue('cost_center', 'IDLE', 'Idle');
        $dimensions->create('project', 'Project');
        $dimensions->addValue('project', 'P1', 'P1');

        ($this->post)('2027-01-05', 'main_cash', 'sales_revenue', '1000', ['cost_center' => 'SHOP', 'project' => 'P1']);
        ($this->post)('2027-01-06', 'rent_expense', 'main_cash', '300', ['cost_center' => ['100' => 1, '200' => 2]]);
        ($this->post)('2027-01-07', 'general_expense', 'main_cash', '70');
        ($this->post)('2027-02-07', 'general_expense', 'main_cash', '8', ['cost_center' => 'SHOP']);
        ($this->post)('2027-12-31', 'general_expense', 'main_cash', '9', ['cost_center' => 'SHOP'], adjusting: true);
        $this->books->journal()->on('2027-01-07')->debit('main_cash', egp('5'), dimensions: ['cost_center' => 'SHOP'])->credit('capital', egp('5'))->post();
    });

    it('limits the income statement to one value or branch', function () {
        $profit = fn (array $dimension) => $this->books->incomeStatement('2027-01-01', '2027-01-31', $dimension)->netProfit->amount();

        expect($profit(['cost_center', 'SHOP']))->toBe('1000.00')
            ->and($profit(['cost_center', '200']))->toBe('-200.00')
            ->and($profit(['cost_center', 'FACTORY']))->toBe('-300.00')
            ->and($profit(['cost_center', 'IDLE']))->toBe('0.00')
            ->and($this->books->incomeStatement(null, '2027-12-31', ['cost_center', 'SHOP'])->netProfit->amount())->toBe('983.00')
            ->and($this->books->reports()->incomeStatement(null, '2027-12-31', ['cost_center', 'SHOP'], includeAdjusting: false)->netProfit->amount())->toBe('992.00')
            ->and($this->books->incomeStatement(null, '2027-01-31', ['cost_center', 'SHOP'])->toArray()['dimension'])->toBe(['cost_center', 'SHOP'])
            ->and(fn () => $profit(['cost_center', 'X']))->toThrow(DimensionNotFound::class);
    });

    it('compares the values and accounts for what has none', function () {
        $report = $this->books->reports()->dimensionSummary('cost_center', '2027-01-01', '2027-01-31');
        $amounts = fn ($row) => array_map(fn ($money) => $money->amount(), array_values($row->amounts()));

        expect(array_map(fn ($row) => [$row->value->code, $row->level], $report->rows))->toBe([['FACTORY', 0], ['100', 1], ['200', 1], ['SHOP', 0]])
            ->and($amounts($report->row('FACTORY')))->toBe(['0.00', '300.00', '-300.00'])
            ->and($amounts($report->row('100')))->toBe(['0.00', '100.00', '-100.00'])
            ->and($amounts($report->row('SHOP')))->toBe(['1000.00', '0.00', '1000.00'])
            ->and($report->row('IDLE'))->toBeNull()
            ->and($amounts($report->unassigned))->toBe(['0.00', '70.00', '-70.00'])
            ->and($amounts($report->total))->toBe(['1000.00', '370.00', '630.00'])
            ->and($report->total->profit->amount())->toBe($this->books->incomeStatement('2027-01-01', '2027-01-31')->netProfit->amount())
            ->and($report->toArray()['rows'][1])->toBe(['code' => '100', 'name' => 'Line 1', 'level' => 1, 'is_group' => false, 'revenue' => '0.00', 'expense' => '100.00', 'profit' => '-100.00'])
            ->and(json_encode($report))->toContain('"unassigned":{"revenue":"0.00","expense":"70.00","profit":"-70.00"}')
            ->and($report->toCsv())->toContain("SHOP,Shop,1000.00,0.00,1000.00\n")->toEndWith(",Total,1000.00,370.00,630.00\n");
    });
});
