<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Reporting\GeneralLedgerLine;
use MohamedMoussaSoli\Accounting\Reporting\StatementSection;
use MohamedMoussaSoli\Accounting\Reporting\TrialBalance;
use MohamedMoussaSoli\Accounting\Reporting\TrialBalanceRow;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();

    $entry = fn (string $date) => $this->books->journal()->on($date);

    $entry('2027-01-01')->memo('Capital')->debit('main_cash', egp('1000'))->credit('capital', egp('1000'))->post();
    $entry('2027-01-20')->memo('Dollar sale')->debit('main_bank', usd('10'), rate: '48')->credit('sales_revenue', usd('10'), rate: '48')->post();
    $entry('2027-02-10')->memo('Rent')->debit('rent_expense', egp('300'))->credit('main_cash', egp('300'))->post();
    $entry('2027-02-20')->memo('Dollars spent')->debit('general_expense', usd('4'), rate: '50')->credit('main_bank', usd('4'), rate: '50')->post();
    $entry('2027-12-31')->adjusting()->memo('Accrual')->debit('rent_expense', egp('50'))->credit('accrued_expenses', egp('50'))->post();
    $entry('2027-01-05')->debit('main_cash', egp('77777'))->credit('capital', egp('77777'))->saveDraft();
});

function amounts(TrialBalance $report, string $code): array
{
    return array_map(fn ($money) => $money->amount(), $report->row($code)->columns());
}

it('splits opening, movement and closing', function () {
    $report = $this->books->trialBalance('2027-02-01', '2027-02-28');

    expect(amounts($report, '1101'))->toBe(['1000.00', '0.00', '0.00', '300.00', '700.00', '0.00'])
        ->and(amounts($report, '1110'))->toBe(['480.00', '0.00', '0.00', '200.00', '280.00', '0.00'])
        ->and(amounts($report, '3101'))->toBe(['0.00', '1000.00', '0.00', '0.00', '0.00', '1000.00'])
        ->and(amounts($report, '5210'))->toBe(['0.00', '0.00', '300.00', '0.00', '300.00', '0.00'])
        ->and($report->isBalanced())->toBeTrue()
        ->and($report->totals()['debit']->amount())->toBe('500.00')
        ->and($report->totals()['closing_credit']->amount())->toBe('1480.00');
});

it('is right for days inside a period, where stored balances are not enough', function (string $from, string $to, string $debit, string $credit) {
    $row = $this->books->trialBalance($from, $to)->row('1110');

    expect([$row?->debit->amount() ?? '0.00', $row?->credit->amount() ?? '0.00'])->toBe([$debit, $credit]);
})->with([
    'before the sale' => ['2027-01-01', '2027-01-19', '0.00', '0.00'],
    'on the day of the sale' => ['2027-01-20', '2027-01-20', '480.00', '0.00'],
    'the day after' => ['2027-01-21', '2027-02-19', '0.00', '0.00'],
    'across periods' => ['2027-01-20', '2027-02-20', '480.00', '200.00'],
    'whole periods' => ['2027-01-01', '2027-02-28', '480.00', '200.00'],
]);

it('adds groups up without counting them twice', function () {
    $report = $this->books->trialBalance(null, '2027-02-28');

    expect(amounts($report, '1000'))->toBe(['0.00', '0.00', '1480.00', '500.00', '980.00', '0.00'])
        ->and(amounts($report, '1100'))->toBe(['0.00', '0.00', '1480.00', '500.00', '980.00', '0.00'])
        ->and($report->row('1100')->level)->toBe(1)
        ->and($report->totals()['debit']->amount())->toBe('1980.00')
        ->and($report->from)->toBeNull()
        ->and($report->isBalanced())->toBeTrue();
});

it('can leave out adjustments and show untouched accounts', function () {
    $reports = $this->books->reports();

    expect(amounts($reports->trialBalance(null, '2027-12-31'), '5210')[4])->toBe('350.00')
        ->and(amounts($reports->trialBalance(null, '2027-12-31', includeAdjusting: false), '5210')[4])->toBe('300.00')
        ->and($reports->trialBalance(null, '2027-12-30')->row('2130'))->toBeNull()
        ->and($reports->trialBalance(null, '2027-12-31')->row('1102'))->toBeNull()
        ->and($reports->trialBalance(null, '2027-12-31', withZero: true)->row('1102'))->not->toBeNull();
});

it('knows when a trial balance is broken', function () {
    $report = $this->books->trialBalance(null, '2027-02-28');
    $broken = new TrialBalance($report->currency, null, $report->to, [$report->row('1101')]);

    expect($broken->isBalanced())->toBeFalse();
});

it('gives balances by day, by currency and by group', function () {
    expect($this->books->balance('1110')->in('USD')->amount())->toBe('6.00')
        ->and($this->books->balance('1110')->in('EUR')->amount())->toBe('0.00')
        ->and($this->books->balance('1110')->base->amount())->toBe('280.00')
        ->and($this->books->balance('1110', '2027-02-19')->base->amount())->toBe('480.00')
        ->and($this->books->balance('3101')->base->amount())->toBe('1000.00')
        ->and($this->books->balance('1100')->base->amount())->toBe('980.00')
        ->and(array_map(strval(...), $this->books->balance('1100')->byCurrency))->toBe(['EGP' => '700.00 EGP', 'USD' => '6.00 USD'])
        ->and($this->books->balance('5210', includeAdjusting: false)->base->amount())->toBe('300.00')
        ->and($this->books->balance('5210')->base->amount())->toBe('350.00');
});

it('lists an account with a running balance', function () {
    $ledger = $this->books->generalLedger('1110', '2027-02-01', '2027-02-28');
    $rows = fn ($ledger) => $ledger->lines->map(fn (GeneralLedgerLine $row) => [$row->line->entry->memo, $row->debit->amount(), $row->credit->amount(), $row->balance->amount()])->all();

    expect($ledger->opening->amount())->toBe('480.00')
        ->and($ledger->closing->amount())->toBe('280.00')
        ->and($rows($ledger))->toBe([['Dollars spent', '0.00', '200.00', '280.00']])
        ->and($rows($ledger))->toBe($rows($ledger));

    $credit = $this->books->generalLedger('3101', null, '2027-02-28');
    expect($credit->opening->isZero())->toBeTrue()->and($rows($credit))->toBe([['Capital', '0.00', '1000.00', '1000.00']]);
});

it('lists a group, sorted by date and then by posting', function () {
    $this->books->journal()->on('2027-01-10')->memo('Late')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();
    $ledger = $this->books->generalLedger('1100', null, '2027-02-28');

    expect($ledger->lines->map(fn (GeneralLedgerLine $row) => $row->line->entry->memo)->all())->toBe(['Capital', 'Late', 'Dollar sale', 'Rent', 'Dollars spent'])
        ->and($ledger->lines->last()->balance->equals($ledger->closing))->toBeTrue();
});

it('lists one foreign currency', function () {
    $ledger = $this->books->reports()->generalLedger('1100', '2027-02-01', '2027-02-28', 'USD');

    expect((string) $ledger->opening)->toBe('10.00 USD')
        ->and((string) $ledger->closing)->toBe('6.00 USD')
        ->and($ledger->lines->map(fn (GeneralLedgerLine $row) => (string) $row->credit)->all())->toBe(['4.00 USD']);
});

it('leaves adjustments out of a ledger when asked', function () {
    $reports = $this->books->reports();

    expect($reports->generalLedger('5210', null, '2027-12-31')->lines->count())->toBe(2)
        ->and($reports->generalLedger('5210', null, '2027-12-31', includeAdjusting: false)->lines->count())->toBe(1)
        ->and($reports->generalLedger('5210', null, '2027-12-31', includeAdjusting: false)->closing->amount())->toBe('300.00');
});

it('exports to arrays, JSON and CSV', function () {
    $trial = $this->books->trialBalance('2027-02-01', '2027-02-28');
    $ledger = $this->books->generalLedger('1110', '2027-02-01', '2027-02-28');

    expect($trial->toArray()['rows'][2])->toBe([
        'code' => '1101', 'name' => 'Main cash', 'type' => 'asset', 'level' => 2, 'is_group' => false,
        'opening_debit' => '1000.00', 'opening_credit' => '0.00', 'debit' => '0.00', 'credit' => '300.00', 'closing_debit' => '700.00', 'closing_credit' => '0.00',
    ])->and(json_decode(json_encode($trial), true))->toBe($trial->toArray())
        ->and($trial->toArray())->toMatchArray(['currency' => 'EGP', 'from' => '2027-02-01', 'to' => '2027-02-28'])
        ->and($trial->toCsv())->toStartWith("code,name,opening_debit,opening_credit,debit,credit,closing_debit,closing_credit\n")
        ->toContain("1101,\"Main cash\",1000.00,0.00,0.00,300.00,700.00,0.00\n")
        ->toEndWith(",,1480.00,1480.00,500.00,500.00,1480.00,1480.00\n")
        ->and($ledger->toArray())->toBe([
            'account' => ['code' => '1110', 'name' => 'Main bank'], 'currency' => 'EGP', 'from' => '2027-02-01', 'to' => '2027-02-28',
            'opening' => '480.00', 'closing' => '280.00',
            'lines' => [['date' => '2027-02-20', 'entry_id' => $ledger->lines->first()->line->entry_id, 'number' => 'GEN-2027-000004', 'account' => '1110', 'memo' => 'Dollars spent', 'debit' => '0.00', 'credit' => '200.00', 'balance' => '280.00']],
        ])
        ->and(json_decode(json_encode($ledger), true))->toBe($ledger->toArray())
        ->and($ledger->toCsv())->toBe(
            "date,number,account,memo,debit,credit,balance\n,,,Opening,,,480.00\n2027-02-20,GEN-2027-000004,1110,\"Dollars spent\",0.00,200.00,280.00\n,,,Closing,,,280.00\n"
        );
});

it('disarms spreadsheet formulas but not negative amounts', function () {
    $this->books->journal()->on('2027-03-01')->memo('=HYPERLINK("x")')->debit('rent_expense', egp('900'))->credit('main_cash', egp('900'))->post();

    expect($this->books->generalLedger('1101', '2027-03-01', '2027-03-01')->toCsv())
        ->toContain('"\'=HYPERLINK(""x"")",0.00,900.00,-200.00');
});

it('refuses a range that ends before it starts, and foreign accounts', function () {
    $foreign = Books::open('OTHER')->account('1101');

    expect(fn () => $this->books->trialBalance('2027-02-01', '2027-01-31'))->toThrow(InvalidDate::class)
        ->and(fn () => $this->books->generalLedger('1101', '2027-02-01', '2027-01-31'))->toThrow(InvalidDate::class)
        ->and(fn () => $this->books->generalLedger($foreign, null, '2027-01-31'))->toThrow(EntityMismatch::class)
        ->and(fn () => $this->books->balance($foreign))->toThrow(EntityMismatch::class);
});

it('keeps entities apart', function () {
    $other = Books::open('OTHER');
    $other->journal()->on('2027-01-01')->debit('main_cash', egp('5'))->credit('capital', egp('5'))->post();

    expect($other->balance('1101')->base->amount())->toBe('5.00')
        ->and($other->trialBalance(null, '2027-01-15')->totals()['debit']->amount())->toBe('5.00')
        ->and($this->books->balance('1101')->base->amount())->toBe('700.00');
});

it('nets a contra account against its group', function () {
    $this->books->accounts()->create('1600', 'Spare', AccountType::Asset, group: true);
    $this->books->journal()->on('2027-01-01')->debit('depreciation_expense', egp('40'))->credit('accumulated_depreciation', egp('40'))->post();

    expect($this->books->balance('1590')->base->amount())->toBe('40.00')
        ->and($this->books->balance('1500')->base->amount())->toBe('-40.00')
        ->and($this->books->balance('1600')->base->isZero())->toBeTrue();
});

it('carries openings up through every level', function () {
    $report = $this->books->trialBalance('2027-02-01', '2027-02-28');

    // 1000 of cash and 480 of dollars in the bank, both opened in January.
    expect(amounts($report, '1100'))->toBe(['1480.00', '0.00', '0.00', '500.00', '980.00', '0.00'])
        ->and(amounts($report, '1000'))->toBe(['1480.00', '0.00', '0.00', '500.00', '980.00', '0.00']);
});

it('is only balanced when the opening, the movement and the closing are', function (string $opening, string $debit, string $closing, bool $balanced) {
    $row = new TrialBalanceRow($this->books->account('1101'), 1, egp($opening), egp($debit), egp('0'), egp($closing));

    expect((new TrialBalance(Currency::of('EGP'), null, LedgerDate::parse('2027-01-31'), [$row]))->isBalanced())->toBe($balanced);
})->with([['1', '0', '0', false], ['0', '1', '0', false], ['0', '0', '1', false], ['0', '0', '0', true]]);

it('exports a whole history, which has no start', function () {
    $trial = $this->books->trialBalance(null, '2027-01-31');
    $ledger = $this->books->generalLedger('1101', null, '2027-01-31');

    expect($trial->toArray()['from'])->toBeNull()
        ->and($trial->toArray()['totals'])->toBe(['opening_debit' => '0.00', 'opening_credit' => '0.00', 'debit' => '1480.00', 'credit' => '1480.00', 'closing_debit' => '1480.00', 'closing_credit' => '1480.00'])
        ->and($ledger->toArray()['from'])->toBeNull()
        ->and(last(explode("\n", trim($trial->toCsv()))))->toBe(',,0.00,0.00,1480.00,1480.00,1480.00,1480.00');
});

it('prefers what a line says over the memo of its entry', function () {
    $this->books->journal()->on('2027-03-01')->memo('Entry')->debit('main_cash', egp('1'), description: 'Line')->credit('capital', egp('1'))->post();

    expect($this->books->generalLedger('1101', '2027-03-01', '2027-03-01'))
        ->toArray()->toHaveKey('lines.0.memo', 'Line')
        ->toCsv()->toContain(',Line,')->not->toContain('Entry')
        ->and($this->books->generalLedger('3101', '2027-03-01', '2027-03-01')->toArray())->toHaveKey('lines.0.memo', 'Entry');
});

it('leaves out adjustments, not everything else', function () {
    $numbers = fn (bool $adjusting) => $this->books->reports()->generalLedger('5210', '2027-01-01', '2027-12-31', includeAdjusting: $adjusting)->lines->map(fn (GeneralLedgerLine $row) => $row->line->entry->memo)->all();

    expect($numbers(true))->toBe(['Rent', 'Accrual'])->and($numbers(false))->toBe(['Rent']);
});

it('exports the statements in full', function () {
    $this->books->dimensions()->create('branch', 'Branch');
    $this->books->dimensions()->addValue('branch', 'CAI', 'Cairo');
    $this->books->journal()->on('2027-02-25')->debit('rent_expense', egp('5'), dimensions: ['branch' => 'CAI'])->credit('main_cash', egp('5'))->post();

    $balanceSheet = $this->books->balanceSheet('2027-12-31');
    $income = $this->books->incomeStatement('2027-02-01', '2027-02-28');
    $branches = $this->books->reports()->dimensionSummary('branch', '2027-02-01', '2027-02-28');
    $row = fn (string $code, string $name, int $level, bool $isGroup, string $amount) => ['code' => $code, 'name' => $name, 'level' => $level, 'is_group' => $isGroup, 'amount' => $amount];
    $section = fn (string $key, string $name, bool $isSubtotal, array $rows, string $total) => ['key' => $key, 'name' => $name, 'is_subtotal' => $isSubtotal, 'rows' => $rows, 'total' => $total];

    expect($balanceSheet->jsonSerialize())->toBe([
        'currency' => 'EGP',
        'as_of' => '2027-12-31',
        'assets' => $section('asset', 'Assets', false, [
            $row('1000', 'Assets', 0, true, '975.00'),
            $row('1100', 'Cash and cash equivalents', 1, true, '975.00'),
            $row('1101', 'Main cash', 2, false, '695.00'),
            $row('1110', 'Main bank', 2, false, '280.00'),
        ], '975.00'),
        'liabilities' => $section('liability', 'Liabilities', false, [
            $row('2000', 'Liabilities', 0, true, '50.00'),
            $row('2100', 'Payables', 1, true, '50.00'),
            $row('2130', 'Accrued expenses', 2, false, '50.00'),
        ], '50.00'),
        'equity' => $section('equity', 'Equity', false, [$row('3000', 'Equity', 0, true, '1000.00'), $row('3101', 'Capital', 1, false, '1000.00')], '1000.00'),
        'prior_earnings' => '0.00',
        'current_earnings' => '-75.00',
        'total_equity' => '925.00',
    ])->and($balanceSheet->toCsv())->toBe(<<<'CSV'
        section,code,name,amount
        Assets,1000,Assets,975.00
        Assets,1100,"Cash and cash equivalents",975.00
        Assets,1101,"Main cash",695.00
        Assets,1110,"Main bank",280.00
        Assets,,,975.00
        Liabilities,2000,Liabilities,50.00
        Liabilities,2100,Payables,50.00
        Liabilities,2130,"Accrued expenses",50.00
        Liabilities,,,50.00
        Equity,3000,Equity,1000.00
        Equity,3101,Capital,1000.00
        Equity,,,1000.00
        "Prior earnings",,,0.00
        "Current earnings",,,-75.00
        "Total equity",,,925.00

        CSV);

    expect($income->jsonSerialize())->toBe([
        'currency' => 'EGP',
        'from' => '2027-02-01',
        'to' => '2027-02-28',
        'dimension' => null,
        'sections' => [
            $section('sales', 'Net sales', false, [], '0.00'),
            $section('cost_of_sales', 'Cost of sales', false, [], '0.00'),
            $section('gross_profit', 'Gross profit', true, [], '0.00'),
            $section('operating_expenses', 'Operating expenses', false, [$row('5210', 'Rent', 0, false, '-305.00'), $row('5250', 'General expenses', 0, false, '-200.00')], '-505.00'),
            $section('operating_profit', 'Operating profit', true, [], '-505.00'),
            $section('other_income', 'Other income', false, [], '0.00'),
            $section('finance_costs', 'Finance costs', false, [], '0.00'),
            $section('profit_before_tax', 'Profit before tax', true, [], '-505.00'),
            $section('income_tax', 'Income tax', false, [], '0.00'),
        ],
        'net_profit' => '-505.00',
    ])->and($income->toCsv())->toBe(<<<'CSV'
        section,code,name,amount
        "Net sales",,,0.00
        "Cost of sales",,,0.00
        "Gross profit",,,0.00
        "Operating expenses",5210,Rent,-305.00
        "Operating expenses",5250,"General expenses",-200.00
        "Operating expenses",,,-505.00
        "Operating profit",,,-505.00
        "Other income",,,0.00
        "Finance costs",,,0.00
        "Profit before tax",,,-505.00
        "Income tax",,,0.00
        "Net profit",,,-505.00

        CSV);

    expect($branches->jsonSerialize())->toBe([
        'dimension' => 'branch',
        'currency' => 'EGP',
        'from' => '2027-02-01',
        'to' => '2027-02-28',
        'rows' => [['code' => 'CAI', 'name' => 'Cairo', 'level' => 0, 'is_group' => false, 'revenue' => '0.00', 'expense' => '5.00', 'profit' => '-5.00']],
        'unassigned' => ['revenue' => '0.00', 'expense' => '500.00', 'profit' => '-500.00'],
        'total' => ['revenue' => '0.00', 'expense' => '505.00', 'profit' => '-505.00'],
    ])->and($branches->toCsv())->toBe(<<<'CSV'
        code,name,revenue,expense,profit
        CAI,Cairo,0.00,5.00,-5.00
        ,Unassigned,0.00,500.00,-500.00
        ,Total,0.00,505.00,-505.00

        CSV)
        ->and($this->books->reports()->dimensionSummary('branch', null, '2027-02-28')->jsonSerialize()['from'])->toBeNull();
});

it('falls back to a name it has', function () {
    $section = fn (array $name) => new StatementSection('sales', $name, egp('0'));

    app()->setLocale('ar');
    config(['app.fallback_locale' => 'en']);

    expect($section(['en' => 'Sales', 'ar' => 'المبيعات'])->displayName())->toBe('المبيعات')
        ->and($section(['fr' => 'Ventes', 'en' => 'Sales'])->displayName())->toBe('Sales')
        ->and($section(['fr' => 'Ventes'])->displayName())->toBe('Ventes')
        ->and($section([])->displayName())->toBe('sales');
});
