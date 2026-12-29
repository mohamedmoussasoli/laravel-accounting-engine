<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetControl;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetScope;
use MohamedMoussaSoli\Accounting\Budgeting\Events\BudgetOverrun;
use MohamedMoussaSoli\Accounting\Budgeting\Models\Budget;
use MohamedMoussaSoli\Accounting\Budgeting\Models\BudgetLine;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\BudgetExceeded;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionInUse;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidBudget;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $dimensions = $this->books->dimensions();
    $dimensions->create('cost_center', 'Cost center');
    $dimensions->addValue('cost_center', 'FACTORY', 'Factory', group: true);
    $dimensions->addValue('cost_center', '100', 'Line 1', parent: 'FACTORY');
    $dimensions->addValue('cost_center', '200', 'Line 2', parent: 'FACTORY');
    $dimensions->addValue('cost_center', 'ADMIN', 'Administration');

    $this->budgets = $this->books->budgets();
    $this->year = $this->books->periods()->on('2027-01-01')->fiscalYear;
    $this->budget = fn (BudgetControl $control = BudgetControl::Block, BudgetScope $scope = BudgetScope::YearToDate, string $name = 'Main'): Budget => $this->budgets->create($this->year, $name, $control, $scope);
    $this->entry = fn (string $amount, string $on = '2027-01-15', string|array|null $center = null, string $account = 'rent_expense'): JournalBuilder => $this->books->journal()->on($on)
        ->debit($account, egp($amount), dimensions: $center === null ? [] : ['cost_center' => $center])->credit('main_cash', egp($amount));
    $this->spend = fn (mixed ...$spend): JournalEntry => ($this->entry)(...$spend)->post();
});

afterEach(fn () => expect($this->books->verifier()->problems())->toBe([]));

it('compares what was planned with what happened', function () {
    $budget = ($this->budget)(BudgetControl::Report);
    $this->budgets->set($budget, '5210', egp('1000'));
    $this->budgets->set($budget, '5200', [1 => egp('300'), 2 => egp('200')]);
    $this->budgets->set($budget, '5210', egp('240'), ['cost_center', 'FACTORY']);
    $this->budgets->set($budget, '4101', egp('1200'));
    ($this->spend)('100', center: ['100' => 1, 'ADMIN' => 1]);
    ($this->spend)('60', '2027-03-15', account: 'general_expense');
    $this->books->journal()->on('2027-02-10')->debit('main_cash', egp('250'))->credit('sales_revenue', egp('250'))->post();

    $report = $this->budgets->compare($budget, '2027-01-10', '2027-02-02');
    $row = fn (string $account, ?string $value = null) => [$report->row($account, $value)->planned->amount(), $report->row($account, $value)->actual->amount(), $report->row($account, $value)->remaining()->amount(), $report->row($account, $value)->percent()];

    // Twelfths of 1000 give the first months a piaster more.
    expect([$report->from->format('Y-m-d'), $report->to->format('Y-m-d')])->toBe(['2027-01-01', '2027-02-28'])
        ->and($row('4101'))->toBe(['200.00', '250.00', '-50.00', '125.0'])
        ->and($row('5200'))->toBe(['500.00', '100.00', '400.00', '20.0'])
        ->and($row('5210'))->toBe(['166.68', '100.00', '66.68', '60.0'])
        ->and($row('5210', 'FACTORY'))->toBe(['40.00', '50.00', '-10.00', '125.0'])
        ->and($report->row('5210', 'ADMIN'))->toBeNull()
        ->and(array_map(fn ($line) => $line->account->code.$line->value?->code, $report->rows))->toBe(['4101', '5200', '5210', '5210FACTORY']);

    $whole = $this->budgets->compare($budget);
    expect($whole->row('5200')->actual->amount())->toBe('160.00')->and($whole->row('5210')->planned->amount())->toBe('1000.00');
});

it('exports the comparison', function () {
    $budget = ($this->budget)(BudgetControl::Report);
    $this->budgets->set($budget, '5210', [2 => egp('10')], ['cost_center', 'ADMIN']);
    $report = $this->budgets->compare($budget, '2027-01-01', '2027-01-31');

    expect(json_decode((string) json_encode($report), true))->toBe([
        'budget' => 'Main', 'currency' => 'EGP', 'from' => '2027-01-01', 'to' => '2027-01-31',
        'rows' => [['code' => '5210', 'name' => $this->books->account('5210')->displayName(), 'value' => 'ADMIN', 'value_name' => 'Administration', 'planned' => '0.00', 'actual' => '0.00', 'remaining' => '0.00', 'percent' => null]],
    ])->and($report->toCsv())->toContain('code,name,value,planned,actual,remaining,percent')->toContain('ADMIN,0.00,0.00,0.00,');
});

it('stops an entry that goes over the budget', function () {
    $this->budgets->set(($this->budget)(), '5210', egp('1200'));
    ($this->spend)('60');
    ($this->spend)('40');

    expect(fn () => ($this->spend)('0.01'))->toThrow(BudgetExceeded::class, '[5210] would reach 100.01 EGP by 2027-01-31, but the budget [Main] only has 100.00 EGP.')
        ->and($this->books->balance('5210')->base->amount())->toBe('100.00')
        ->and(($this->spend)('100', '2027-02-15')->isPosted())->toBeTrue();
});

it('knows how long an amount can be used', function (BudgetScope $scope, array $attempts) {
    $this->budgets->set(($this->budget)(scope: $scope), '5210', [1 => egp('100'), 2 => egp('100'), 3 => egp('100')]);

    foreach ($attempts as [$on, $amount, $fits]) {
        try {
            $actual = ($this->spend)($amount, $on)->isPosted();
        } catch (BudgetExceeded) {
            $actual = false;
        }

        expect($actual)->toBe($fits, "{$amount} on {$on}");
    }
})->with([
    'its own period' => [BudgetScope::Period, [['2027-01-31', '100', true], ['2027-01-01', '1', false], ['2027-02-01', '100.01', false], ['2027-03-31', '100', true], ['2027-02-28', '100', true], ['2027-04-01', '1', false]]],
    // 100 in January leaves 150 for February, and that takes from March too.
    'the year so far' => [BudgetScope::YearToDate, [['2027-01-31', '101', false], ['2027-02-10', '200', true], ['2027-01-15', '1', false], ['2027-03-10', '100', true], ['2027-12-31', '1', false]]],
    'the whole year' => [BudgetScope::Year, [['2027-01-31', '299', true], ['2027-12-31', '1', true], ['2027-06-01', '1', false]]],
]);

it('watches groups and cost centers', function () {
    $budget = ($this->budget)(scope: BudgetScope::Year);
    $this->budgets->set($budget, '5200', egp('100'));
    $this->budgets->set($budget, '5210', egp('50'), ['cost_center', 'FACTORY']);

    ($this->spend)('60', center: ['100' => 1, '200' => 1, 'ADMIN' => 4]);
    expect(fn () => ($this->spend)('31', center: '100'))->toThrow(BudgetExceeded::class, '[5210] of [FACTORY] would reach 51.00 EGP')
        ->and(fn () => ($this->spend)('41', account: 'general_expense'))->toThrow(BudgetExceeded::class, '[5200] would reach 101.00 EGP')
        ->and(($this->spend)('30', center: '200')->isPosted())->toBeTrue()
        ->and(($this->spend)('10')->isPosted())->toBeTrue();
});

it('only warns when that is wanted', function () {
    Event::fake([BudgetOverrun::class]);
    $budget = ($this->budget)(BudgetControl::Warn);
    $this->budgets->set($budget, '5210', egp('1200'), ['cost_center', 'ADMIN']);
    ($this->spend)('100', center: 'ADMIN');
    Event::assertNotDispatched(BudgetOverrun::class);
    $entry = ($this->spend)('5', center: 'ADMIN');

    Event::assertDispatched(BudgetOverrun::class, fn (BudgetOverrun $event) => $event->entry->is($entry) && $event->budget->is($budget) && $event->account->code === '5210'
        && $event->value->code === 'ADMIN' && $event->planned->amount() === '100.00' && $event->actual->amount() === '105.00' && $event->until->format('Y-m-d') === '2027-01-31');
    expect(AuditEvent::query()->where('event', 'budget.overrun')->sole()->payload)->toEqual([
        'budget' => 'Main', 'account' => '5210', 'value' => 'ADMIN', 'until' => '2027-01-31', 'planned' => '100.00 EGP', 'actual' => '105.00 EGP',
    ]);
});

it('checks every budget by its own control', function () {
    Event::fake([BudgetOverrun::class]);
    $this->budgets->set(($this->budget)(BudgetControl::Warn, BudgetScope::Year, 'Soft'), '5210', egp('10'));
    $this->budgets->set(($this->budget)(BudgetControl::Block, BudgetScope::Year, 'Hard'), '5210', egp('20'));
    $this->budgets->set(($this->budget)(BudgetControl::Report, BudgetScope::Year, 'Plan'), '5210', egp('1'));
    ($this->spend)('15');

    expect(fn () => ($this->spend)('6'))->toThrow(BudgetExceeded::class, '[Hard]');
    Event::assertDispatchedTimes(BudgetOverrun::class, 1);
});

it('holds back assets, but no revenue or debts', function () {
    $budget = ($this->budget)(scope: BudgetScope::Year);
    $this->budgets->set($budget, '1401', egp('10'));
    $this->budgets->set($budget, '4101', egp('10'));

    expect(fn () => ($this->spend)('11', account: 'prepaid_expenses'))->toThrow(BudgetExceeded::class)
        ->and($this->books->journal()->on('2027-01-10')->debit('main_cash', egp('99'))->credit('sales_revenue', egp('99'))->post()->isPosted())->toBeTrue()
        ->and($this->books->journal()->on('2027-01-10')->debit('sales_revenue', egp('50'))->credit('main_cash', egp('50'))->post()->isPosted())->toBeTrue();
});

it('lets through what does not add to it', function () {
    $budget = ($this->budget)(BudgetControl::Report, BudgetScope::Year);
    $this->budgets->set($budget, '5200', egp('10'));
    $big = ($this->spend)('50', center: '100');
    $this->budgets->control($budget, BudgetControl::Block);

    // Already over: what moves within the group, gives back or belongs elsewhere is fine.
    $this->books->journal()->on('2027-01-16')->debit('general_expense', egp('20'))->credit('rent_expense', egp('20'))->post();
    $this->books->journal()->on('2027-01-16')->debit('main_cash', egp('5'))->credit('rent_expense', egp('5'))->post();
    $this->books->journal()->on('2027-01-16')->debit('main_cash', egp('5'))->credit('capital', egp('5'))->post();

    expect($this->books->reverse($big)->isPosted())->toBeTrue()->and(fn () => ($this->spend)('100'))->toThrow(BudgetExceeded::class);
});

it('lets a reversal through that gives an expense back', function () {
    $refund = $this->books->journal()->on('2027-01-10')->debit('main_cash', egp('50'))->credit('rent_expense', egp('50'))->post();
    $this->budgets->set(($this->budget)(), '5210', egp('0'));
    ($this->spend)('50');

    expect($this->books->reverse($refund)->isPosted())->toBeTrue()->and($this->books->balance('5210')->base->amount())->toBe('50.00');
});

it('counts adjusting entries in the last period', function () {
    $budget = ($this->budget)(scope: BudgetScope::Period);
    $this->budgets->set($budget, '5210', [12 => egp('10')]);
    ($this->entry)('10', '2027-12-31')->adjusting()->post();

    expect(fn () => ($this->spend)('1', '2027-12-01'))->toThrow(BudgetExceeded::class)
        ->and($this->budgets->compare($budget, '2027-12-31', '2027-12-31')->row('5210')->actual->amount())->toBe('10.00');
});

it('does not count the closing of the year', function () {
    $budget = ($this->budget)();
    $this->budgets->set($budget, '5210', egp('1200'));
    ($this->spend)('100');
    $this->books->yearEnd()->close($this->year);

    expect($this->budgets->compare($budget)->row('5210')->actual->amount())->toBe('100.00');
});

it('replaces and removes a plan', function () {
    $budget = ($this->budget)(scope: BudgetScope::Year);
    $this->budgets->set($budget, '5210', egp('100'));
    $this->budgets->set($budget, '5210', egp('50'), ['cost_center', 'ADMIN']);
    $this->budgets->set($budget, '5210', [1 => egp('20')]);

    expect(BudgetLine::query()->count())->toBe(24)
        ->and($this->budgets->compare($budget)->row('5210')->planned->amount())->toBe('20.00')
        ->and($this->budgets->compare($budget)->row('5210', 'ADMIN')->planned->amount())->toBe('50.00')
        ->and(AuditEvent::query()->where('event', 'budget.line_set')->latest('id')->first()->payload)->toEqual(['account' => '5210', 'value' => null, 'total' => '20.00 EGP']);

    $this->budgets->remove($budget, '5210');
    $this->budgets->remove($budget, '5210', ['cost_center', 'ADMIN']);
    expect(BudgetLine::query()->exists())->toBeFalse()->and(($this->spend)('500')->isPosted())->toBeTrue();
});

it('changes its control and scope', function () {
    $budget = ($this->budget)(BudgetControl::Block, BudgetScope::Period);
    $this->budgets->set($budget, '5210', egp('12'));
    $budget = $this->budgets->control($budget, BudgetControl::Warn);
    expect([$budget->control, $budget->scope])->toBe([BudgetControl::Warn, BudgetScope::Period])->and(($this->spend)('5')->isPosted())->toBeTrue();

    $this->budgets->control($budget, BudgetControl::Block, BudgetScope::Year);
    expect(($this->spend)('7')->isPosted())->toBeTrue()->and(fn () => ($this->spend)('1'))->toThrow(BudgetExceeded::class);

    $this->budgets->delete($budget);
    expect(($this->spend)('1')->isPosted())->toBeTrue()->and($this->budgets->query()->exists())->toBeFalse();
});

it('covers its own year only', function () {
    $next = $this->books->periods()->createYear('2028-01-01');
    $this->budgets->set(($this->budget)(), '5210', egp('0'));

    expect(($this->spend)('5', '2028-01-10')->isPosted())->toBeTrue()
        ->and($this->budgets->create($next, 'Main')->control)->toBe(BudgetControl::Report)
        ->and(fn () => ($this->budget)())->toThrow(InvalidBudget::class, 'already has');
});

it('values foreign spending in the base currency', function () {
    $this->budgets->set(($this->budget)(scope: BudgetScope::Year), '5210', egp('500'));
    $spend = fn (string $rate) => $this->books->journal()->on('2027-01-15')->debit('rent_expense', usd('10'), rate: $rate)->credit('main_bank', usd('10'), rate: $rate)->post();

    expect(fn () => $spend('50.1'))->toThrow(BudgetExceeded::class)->and($spend('50')->isPosted())->toBeTrue();
});

it('refuses what is no budget', function (Closure $act, string $exception, string $message) {
    expect(fn () => $act->bindTo($this)())->toThrow($exception, $message);
})->with([
    'no name' => [fn () => $this->budgets->create($this->year, ' '), InvalidBudget::class, '1 to 191'],
    'a long name' => [fn () => $this->budgets->create($this->year, str_repeat('ع', 192)), InvalidBudget::class, '1 to 191'],
    'a year of another entity' => [fn () => Books::open('OTHER')->budgets()->create($this->year, 'X'), EntityMismatch::class, 'fiscal year'],
    'a budget of another entity' => [fn () => Books::open('OTHER')->budgets()->compare(($this->budget)()), EntityMismatch::class, 'budget'],
    'an amount below zero' => [fn () => $this->budgets->set(($this->budget)(), '5210', [1 => egp('-1')]), InvalidBudget::class, 'not negative'],
    'an amount in another currency' => [fn () => $this->budgets->set(($this->budget)(), '5210', usd('1')), InvalidBudget::class, 'in EGP'],
    'an unknown period' => [fn () => $this->budgets->set(($this->budget)(), '5210', [0 => egp('1')]), InvalidBudget::class, 'no ordinary period [0]'],
    'the adjusting period' => [fn () => $this->budgets->set(($this->budget)(), '5210', [13 => egp('1')]), InvalidBudget::class, 'no ordinary period [13]'],
    'an unknown cost center' => [fn () => $this->budgets->set(($this->budget)(), '5210', egp('1'), ['cost_center', 'X']), DimensionNotFound::class, '[X]'],
    'days outside the year' => [fn () => $this->budgets->compare(($this->budget)(), '2028-01-01', '2028-01-31'), InvalidBudget::class, 'no period between'],
]);

it('keeps the accounts and centers it needs', function () {
    $this->budgets->set(($this->budget)(), '5210', egp('1'), ['cost_center', 'ADMIN']);

    expect(fn () => $this->books->accounts()->delete('5210'))->toThrow(AccountInUse::class)
        ->and(fn () => $this->books->dimensions()->deleteValue('cost_center', 'ADMIN'))->toThrow(DimensionInUse::class);
});

it('holds nothing back when the feature is off, and still compares', function () {
    $budget = ($this->budget)();
    $this->budgets->set($budget, '5210', egp('0'));
    $this->books->features()->disable('budgets');

    expect(($this->spend)('5')->isPosted())->toBeTrue()
        ->and($this->budgets->compare($budget)->row('5210')->remaining())->toEqual(Money::of('-5', 'EGP'))
        ->and(fn () => $this->budgets->set($budget, '5210', egp('1')))->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->budgets->control($budget, BudgetControl::Warn))->toThrow(FeatureDisabled::class)
        ->and(fn () => ($this->budget)(name: 'B'))->toThrow(FeatureDisabled::class);
});

it('works with budgets of a list', function () {
    ($this->budget)();
    ($this->budget)(name: 'Revised');

    foreach ($this->budgets->query()->get() as $budget) {
        $this->budgets->set($budget, '5210', egp('12'));
        expect($this->budgets->compare($this->budgets->query()->get()->firstOrFail('id', $budget->id))->rows)->toHaveCount(1);
    }
});
