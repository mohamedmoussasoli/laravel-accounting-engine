<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Consolidation\ConsolidatedReport;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\EntityAccounting;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidConsolidation;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $this->books->features()->enable('consolidation');
    $this->group = $this->books->consolidation();
    $this->post = fn (EntityAccounting $books, string $on, string $debit, string $credit, Money $amount) => $books->journal()->on($on)
        ->debit($books->accounts()->find($debit) ?? $debit, $amount)->credit($books->accounts()->find($credit) ?? $credit, $amount)->post();
    ($this->post)($this->books, '2027-01-01', 'main_cash', 'capital', egp('10000'));

    // A company that starts with a capital on the first day.
    $this->company = function (string $code = 'SUB', string $capital = '1000', string $currency = 'EGP') {
        $books = Books::open($code, $currency);
        ($this->post)($books, '2027-01-01', 'main_cash', 'capital', Money::of($capital, $currency));

        return $books;
    };
    $this->buy = function (string $cost, string $code = 'SUB', string $percent = '100', string $on = '2027-01-01', array $accounts = []) {
        ($this->post)($this->books, $on, 'investments_in_subsidiaries', 'main_cash', egp($cost));

        return $this->group->include($code, $on, egp($cost), $percent, $accounts);
    };
    $this->report = function (string $from = '2027-01-01', string $to = '2027-01-31'): ConsolidatedReport {
        $report = $this->group->report($from, $to);

        // Every company adds nothing to the difference between debits and credits.
        expect($report->balanceSheet->isBalanced())->toBeTrue();
        foreach ([...array_map(strval(...), array_keys($report->rows[0]->amounts)), null] as $code) {
            expect(array_sum(array_map(fn ($row) => $code === null ? $row->eliminated->minor : $row->amounts[$code]->minor, $report->rows)))->toBe(0);
        }

        return $report;
    };
    $this->totals = fn (ConsolidatedReport $report, string ...$codes) => array_map(fn (string $code) => $report->row($code)?->total->amount(), $codes);
});

it('shows a parent alone as it is', function () {
    ($this->post)($this->books, '2027-01-10', 'main_cash', 'sales_revenue', egp('50'));
    $report = ($this->report)();

    expect($report->incomeStatement->toArray())->toBe($this->books->reports()->incomeStatement('2027-01-01', '2027-01-31')->toArray())
        ->and($report->balanceSheet->toArray())->toBe($this->books->reports()->balanceSheet('2027-01-31')->toArray())
        ->and($report->groupProfit()->amount())->toBe('50.00');
});

it('adds a company up that belongs to the group alone', function () {
    $sub = ($this->company)();
    ($this->buy)('1000');
    ($this->post)($sub, '2027-01-10', 'main_cash', 'sales_revenue', egp('300'));
    ($this->post)($sub, '2027-01-11', 'rent_expense', 'main_cash', egp('100'));
    ($this->post)($this->books, '2027-01-12', 'main_cash', 'service_revenue', egp('40'));
    $report = ($this->report)();

    // The capital of the company and the price for it are both gone.
    expect(($this->totals)($report, '1101', '1701', '3101', '4101', '4102', '5210', '1801', '3601'))->toBe(['10240.00', '0.00', '-10000.00', '-300.00', '-40.00', '100.00', null, null])
        ->and($report->incomeStatement->netProfit->amount())->toBe('240.00')
        ->and($report->groupProfit()->amount())->toBe('240.00')
        ->and($report->balanceSheet->currentEarnings->amount())->toBe('240.00')
        ->and($report->balanceSheet->totalEquity()->amount())->toBe('10240.00')
        ->and($report->row('1101')->amounts['SUB']->amount())->toBe('1200.00');
});

it('shows the part of other owners', function () {
    $sub = ($this->company)();
    ($this->buy)('900', percent: '75');
    ($this->post)($sub, '2027-01-10', 'main_cash', 'sales_revenue', egp('200'));
    $report = ($this->report)();

    // Paid 900 for 750. Others have a quarter of 1000, and of the profit.
    expect(($this->totals)($report, '1801', '3601'))->toBe(['150.00', '-250.00'])
        ->and($report->othersProfit->amount())->toBe('50.00')
        ->and($report->groupProfit()->amount())->toBe('150.00')
        ->and($report->balanceSheet->currentEarnings->amount())->toBe('150.00')
        ->and(collect($report->balanceSheet->equity->rows)->firstWhere('account.code', '3601')->amount->amount())->toBe('300.00');
});

it('leaves out what a company earned before the group had it', function () {
    $sub = ($this->company)();
    ($this->post)($sub, '2027-01-10', 'main_cash', 'sales_revenue', egp('500'));
    ($this->buy)('1500', on: '2027-01-15');
    ($this->post)($sub, '2027-01-16', 'main_cash', 'sales_revenue', egp('70'));
    ($this->post)($sub, '2027-02-16', 'main_cash', 'sales_revenue', egp('30'));

    expect(($this->report)()->groupProfit()->amount())->toBe('70.00')
        ->and(($this->report)(to: '2027-01-14')->rows)->toHaveCount(2)
        ->and(($this->report)(to: '2027-01-15')->groupProfit()->amount())->toBe('0.00');

    // In February, the 70 are retained earnings.
    $report = ($this->report)('2027-02-01', '2027-02-28');
    expect($report->groupProfit()->amount())->toBe('30.00')->and(($this->totals)($report, '3201', '1801'))->toBe(['-70.00', null]);
});

it('counts a low price as a gain', function () {
    ($this->company)();
    ($this->buy)('900');

    expect(($this->totals)(($this->report)(), '1801', '3201'))->toBe([null, '-100.00']);
});

it('translates a company with another currency', function () {
    foreach (['2027-01-01' => '50', '2027-01-31' => '55'] as $day => $rate) {
        $this->books->rates()->set('USD', 'EGP', $rate, $day);
    }
    $this->books->rates()->set('USD', 'EGP', '52', '2027-01-31', 'average');
    $sub = ($this->company)(capital: '100', currency: 'USD');
    ($this->buy)('5000', percent: '80');
    ($this->post)($sub, '2027-01-10', 'main_cash', 'sales_revenue', usd('20'));
    $report = ($this->report)();

    // 120 dollars are 6600 now, 5000 when they were bought and 1040 of profit:
    // the other 560 come from the rate, 448 for the group. So do 100 of the
    // goodwill, which was 1000.
    expect(($this->totals)($report, '1101', '1801', '3401', '4101'))->toBe(['11600.00', '1100.00', '-548.00', '-1040.00'])
        ->and($report->groupProfit()->amount())->toBe('832.00')
        ->and($report->balanceSheet->assets->total->amount())->toBe('12700.00')
        ->and(collect($report->balanceSheet->equity->rows)->firstWhere('account.code', '3601')->amount->amount())->toBe('1320.00');
});

it('uses the average of every month, also for earlier profit', function () {
    foreach (['2027-01-01' => '50', '2027-01-31' => '50', '2027-02-28' => '50'] as $day => $rate) {
        $this->books->rates()->set('USD', 'EGP', $rate, $day);
    }
    foreach (['2027-01-31' => '51', '2027-02-28' => '53'] as $day => $rate) {
        $this->books->rates()->set('USD', 'EGP', $rate, $day, 'average');
    }
    $sub = ($this->company)(capital: '100', currency: 'USD');
    ($this->buy)('5000');
    ($this->post)($sub, '2027-01-10', 'main_cash', 'sales_revenue', usd('10'));
    ($this->post)($sub, '2027-01-20', 'main_cash', 'sales_revenue', usd('10'));
    ($this->post)($sub, '2027-02-10', 'main_cash', 'sales_revenue', usd('10'));

    expect(($this->report)('2027-01-01', '2027-02-28')->groupProfit()->amount())->toBe('1550.00');
    $report = ($this->report)('2027-02-01', '2027-02-28');
    expect($report->groupProfit()->amount())->toBe('530.00')->and(($this->totals)($report, '3201', '3401'))->toBe(['-1020.00', '50.00']);
});

it('translates what owners do at the rate of that day', function () {
    foreach (['2027-01-01' => '50', '2027-01-20' => '60', '2027-01-31' => '60'] as $day => $rate) {
        $this->books->rates()->set('USD', 'EGP', $rate, $day);
    }
    $sub = ($this->company)(capital: '100', currency: 'USD');
    ($this->buy)('4000', percent: '80');
    ($this->post)($sub, '2027-01-20', 'main_cash', 'capital', usd('10'));

    // 80 % of 600, next to the capital of the parent. Of the 1000 from the rate, 800.
    expect(($this->totals)(($this->report)(), '3101', '3401', '3601'))->toBe(['-10480.00', '-800.00', '-1320.00']);
});

it('never assumes a rate', function () {
    $sub = ($this->company)(capital: '100', currency: 'USD');
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-01');
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-31');
    ($this->buy)('5000');
    ($this->post)($sub, '2027-01-10', 'main_cash', 'sales_revenue', usd('10'));

    expect(fn () => $this->group->report('2027-01-01', '2027-01-31'))->toThrow(ExchangeRateNotFound::class, 'No average rate from USD to EGP for 2027-01-31');
});

it('takes out what the companies have with each other', function () {
    $sub = ($this->company)();
    ($this->buy)('1000');
    ($this->post)($this->books, '2027-01-10', 'intercompany_receivable', 'intercompany_revenue', egp('200'));
    ($this->post)($sub, '2027-01-10', 'intercompany_expenses', 'intercompany_payable', egp('200'));
    $report = ($this->report)();

    expect(($this->totals)($report, '1250', '2170', '4103', '5102'))->toBe(['0.00', '0.00', '0.00', '0.00'])
        ->and($report->row('1250')->eliminated->amount())->toBe('-200.00')
        ->and($report->unmatched)->toBe([])
        ->and($report->incomeStatement->section('sales')->total->amount())->toBe('0.00');
});

it('keeps in sight what the companies do not agree on', function () {
    $sub = ($this->company)();
    ($this->buy)('1000');
    // Two accounts for the same role.
    $this->books->accounts()->create('1251', 'Due from the other one', AccountType::Asset, parent: '1200');
    $this->books->roles()->override('intercompany_receivable', '1251', ['company' => 'X']);
    ($this->post)($this->books, '2027-01-10', '1250', 'service_revenue', egp('120'));
    ($this->post)($this->books, '2027-01-10', '1251', 'service_revenue', egp('80'));
    ($this->post)($sub, '2027-01-10', 'rent_expense', 'intercompany_payable', egp('150'));
    $report = ($this->report)();

    expect($report->row('1250')->total->plus($report->row('1251')->total)->amount())->toBe('50.00')
        ->and(($this->totals)($report, '2170'))->toBe(['0.00'])
        ->and(array_map(strval(...), $report->unmatched))->toBe(['intercompany_receivable/intercompany_payable' => '50.00 EGP']);
});

it('does without roles that a chart does not have', function () {
    config(['accounting.consolidation.intercompany' => [['no_such_role', 'intercompany_payable']]]);
    ($this->post)($this->books, '2027-01-10', 'rent_expense', 'intercompany_payable', egp('5'));

    expect(($this->totals)(($this->report)(), '2170'))->toBe(['-5.00']);
});

it('takes out by hand what only an accountant knows', function () {
    $sub = ($this->company)();
    ($this->buy)('1000');
    // Bought for 60 by the parent, sold to the company for 100, and still there.
    ($this->post)($this->books, '2027-01-09', 'inventory', 'main_cash', egp('60'));
    ($this->post)($this->books, '2027-01-10', 'intercompany_receivable', 'intercompany_revenue', egp('100'));
    ($this->post)($this->books, '2027-01-10', 'cost_of_goods_sold', 'inventory', egp('60'));
    ($this->post)($sub, '2027-01-10', 'inventory', 'intercompany_payable', egp('100'));

    $eliminations = Books::open('ELIM');
    $eliminations->journal()->on('2027-01-31')->debit('intercompany_revenue', egp('100'))->credit('cost_of_goods_sold', egp('60'))->credit('inventory', egp('40'))->post();
    $this->group->eliminateWith('ELIM');
    $report = ($this->report)();

    expect(($this->totals)($report, '1301', '4103', '5101'))->toBe(['60.00', '0.00', '0.00'])
        ->and($report->groupProfit()->amount())->toBe('0.00');

    // Until the goods are sold, the profit is missing from what was earned before.
    expect(($this->totals)(($this->report)('2027-02-01', '2027-02-28'), '1301', '3201'))->toBe(['60.00', '0.00']);
});

it('finds the account of the parent for one with another code', function () {
    $sub = Accounting::createEntity('SUB', 'Other chart', 'EGP');
    $sub->accounts()->create('10', 'Cash', AccountType::Asset);
    $sub->accounts()->create('11', 'Never used', AccountType::Asset);
    $sub->accounts()->create('30', 'Capital', AccountType::Equity);
    $sub->accounts()->create('40', 'Sales', AccountType::Revenue);
    $sub->periods()->createYear('2027-01-01');
    ($this->post)($sub, '2027-01-01', '10', '30', egp('100'));
    ($this->post)($sub, '2027-01-05', '10', '40', egp('7'));

    foreach ([[], ['10' => '1100'], ['10' => '2101'], ['10' => '9']] as $accounts) {
        $this->group->include('SUB', '2027-01-01', egp('100'), accounts: $accounts);
        expect(fn () => $this->group->report('2027-01-01', '2027-01-31'))->toThrow(InvalidConsolidation::class, 'Account [10] of [SUB] needs an account of [ACME] that is no group and also of the type asset');
    }

    ($this->buy)('100', accounts: ['10' => '1101', '40' => '4101']);
    expect(($this->totals)(($this->report)(), '1101', '4101'))->toBe(['10007.00', '-7.00']);
});

it('says the same before and after a year is closed', function () {
    $sub = ($this->company)();
    ($this->buy)('800', percent: '60');
    ($this->post)($sub, '2027-03-10', 'main_cash', 'sales_revenue', egp('500'));
    ($this->post)($this->books, '2027-03-10', 'rent_expense', 'main_cash', egp('20'));
    $before = ($this->report)('2027-01-01', '2027-12-31');

    foreach ([$this->books, $sub] as $books) {
        $books->yearEnd()->close($books->periods()->on('2027-01-01')->fiscalYear()->first());
        $books->periods()->createYear('2028-01-01');
    }

    expect(($this->report)('2027-01-01', '2027-12-31')->toArray())->toBe($before->toArray());
    $next = ($this->report)('2028-01-01', '2028-01-31');
    expect($next->groupProfit()->amount())->toBe('0.00')->and(($this->totals)($next, '3201', '3601'))->toBe(['-280.00', '-600.00']);
});

it('takes dividends of a company to the retained earnings of the group', function () {
    $sub = ($this->company)();
    ($this->buy)('800', percent: '80');
    ($this->post)($sub, '2027-01-20', 'retained_earnings', 'main_cash', egp('100'));

    // Others had 200 and got 20. The 80 of the group are dividend income of the parent.
    expect(($this->totals)(($this->report)(), '3201', '3601'))->toBe(['80.00', '-180.00']);
});

it('needs a role only when something goes there', function () {
    $books = Accounting::createEntity('P', 'Small chart', 'EGP');
    $books->features()->enable('consolidation');
    $books->accounts()->create('1101', 'Cash', AccountType::Asset);
    $books->accounts()->create('3101', 'Capital', AccountType::Equity);
    $books->periods()->createYear('2027-01-01');
    ($this->post)($books, '2027-01-01', '1101', '3101', egp('5'));
    expect($books->consolidation()->report('2027-01-01', '2027-01-31')->rows)->toHaveCount(2);

    ($this->company)();
    $books->consolidation()->include('SUB', '2027-01-01', egp('1000'));
    expect(fn () => $books->consolidation()->report('2027-01-01', '2027-01-31'))->toThrow(AccountRoleNotMapped::class, 'investments_in_subsidiaries');
});

it('writes the worksheet out', function () {
    ($this->company)();
    ($this->buy)('1000');
    $report = ($this->report)();

    expect($report->toCsv())->toBe("code,name,ACME,SUB,eliminated,total\n1101,\"Main cash\",9000.00,1000.00,0.00,10000.00\n1701,\"Investments in subsidiaries\",1000.00,-1000.00,0.00,0.00\n3101,Capital,-10000.00,0.00,0.00,-10000.00\n")
        ->and(json_encode($report))->toBe(json_encode($report->toArray()))
        ->and($report->toArray()['rows'][0])->toBe(['code' => '1101', 'name' => 'Main cash', 'amounts' => ['ACME' => '9000.00', 'SUB' => '1000.00'], 'eliminated' => '0.00', 'total' => '10000.00'])
        ->and($report->row('9'))->toBeNull();

    $empty = Books::open('EMPTY');
    $empty->features()->enable('consolidation');
    expect($empty->consolidation()->report('2027-01-01', '2027-01-31')->toCsv())->toBe("code,name,eliminated,total\n");
});

it('keeps the members of a group', function () {
    ($this->company)();
    $this->group->include('SUB', '2027-01-01', egp('5'), '50.50');
    $member = $this->group->include($this->group->members()->first()->entity, '2027-01-02', percent: '51');

    expect($this->group->members())->toHaveCount(1)
        ->and([$member->percent, $member->cost, $member->acquired_on->format('Y-m-d')])->toBe(['51', 0, '2027-01-02']);

    $this->group->remove('SUB');
    expect($this->group->members())->toHaveCount(0)
        ->and(fn () => $this->group->remove('SUB'))->toThrow(InvalidConsolidation::class, 'it is not part of the group')
        ->and(AuditEvent::query()->where('event', 'like', 'group.%')->orderBy('id')->pluck('event')->all())->toBe(['group.member_set', 'group.member_set', 'group.member_removed']);
});

it('refuses what cannot be in a group', function (Closure $act, string $message) {
    ($this->company)(currency: 'USD');

    expect(fn () => $act->bindTo($this)())->toThrow(InvalidConsolidation::class, $message)->and($this->group->members())->toHaveCount(0);
})->with([
    'unknown' => [fn () => $this->group->include('NOBODY', '2027-01-01'), 'There is no entity [NOBODY].'],
    'itself' => [fn () => $this->group->include('ACME', '2027-01-01'), 'Entity [ACME] cannot be in the group of [ACME]: it is the parent.'],
    'nothing of it' => [fn () => $this->group->include('SUB', '2027-01-01', percent: '0'), 'must be above 0 and at most 100 percent'],
    'more than all' => [fn () => $this->group->include('SUB', '2027-01-01', percent: '100.01'), 'must be above 0 and at most 100 percent'],
    'cost in dollars' => [fn () => $this->group->include('SUB', '2027-01-01', usd('5')), 'its cost must be in EGP and not negative'],
    'negative cost' => [fn () => $this->group->include('SUB', '2027-01-01', egp('-5')), 'its cost must be in EGP and not negative'],
    'eliminations in dollars' => [fn () => $this->group->eliminateWith('SUB'), 'books with eliminations must be in EGP'],
]);

it('works only when the feature is on, and forwards in time', function () {
    expect(fn () => $this->group->report('2027-02-01', '2027-01-31'))->toThrow(InvalidDate::class);

    $this->books->features()->disable('consolidation');
    expect(fn () => $this->group->report('2027-01-01', '2027-01-31'))->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->group->include('SUB2', '2027-01-01'))->toThrow(InvalidConsolidation::class)
        ->and(fn () => $this->group->include('ACME', '2027-01-01'))->toThrow(FeatureDisabled::class);
});
