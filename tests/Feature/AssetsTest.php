<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAsset;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Finance\Assets\AssetBuilder;
use MohamedMoussaSoli\Accounting\Finance\Assets\DepreciationCharge;
use MohamedMoussaSoli\Accounting\Finance\Assets\MovementKind;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

beforeEach(function () {
    $this->books = Books::open();
    $this->assets = $this->books->assets();
    $this->machine = fn (string $cost = '1200', string $on = '2027-01-01'): AssetBuilder => $this->assets->acquire('Machine', egp($cost))->on($on);
    $this->baseOf = fn (string ...$codes) => array_map(fn (string $code) => $this->books->balance($code)->base->amount(), $codes);
    // Cost, depreciation and what is left.
    $this->worth = function (Asset $asset, ?string $asOf = null) {
        $value = $this->assets->value($asset, $asOf);

        return [$value->cost->amount(), $value->depreciation->amount(), $value->bookValue()->amount()];
    };
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);

    // Whatever happens, the register says the same as the books.
    $register = $this->assets->register('2027-12-31');
    expect([$register->cost()->amount(), $register->depreciation()->amount()])
        ->toBe([$this->books->balance('1501', '2027-12-31')->base->amount(), $this->books->balance('1590', '2027-12-31')->base->amount()]);
});

/** @return list<array{string, string}> */
function charges(array $schedule): array
{
    return array_map(fn (DepreciationCharge $charge) => [$charge->day->format('Y-m-d'), $charge->amount->amount()], $schedule);
}

it('buys an asset and depreciates it month by month, down to its residual value', function () {
    $host = Invoice::issue();
    $machine = ($this->machine)('1000')->straightLine(9)->residual(egp('100'))->category('Machines')->reference('B-7')->source($host)->payFrom('main_bank')->refresh();

    expect($machine->number)->toBe('FA-000001')
        ->and($machine->category)->toBe('Machines')
        ->and($machine->source->is($host))->toBeTrue()
        ->and($machine->ends_on->format('Y-m-d'))->toBe('2027-09-30')
        ->and(($this->baseOf)('1501', '1110'))->toBe(['1000.00', '-1000.00']);

    $entry = $machine->movements->first()->entry;
    expect($entry->memo)->toBe('FA-000001 Machine (B-7)')->and($entry->source->is($machine))->toBeTrue()->and($entry->lines->pluck('reference')->all())->toBe(['B-7', 'B-7']);

    $run = $this->assets->depreciate('2027-03-30');
    expect($run->entries)->toHaveCount(2)
        ->and($run->failures)->toBe([])
        ->and($run->entries[1]->entry_date->format('Y-m-d'))->toBe('2027-02-28')
        ->and($run->entries[1]->memo)->toBe('Machine, depreciation')
        ->and(($this->baseOf)('5260', '1590'))->toBe(['200.00', '200.00'])
        ->and(($this->worth)($machine))->toBe(['1000.00', '200.00', '800.00'])
        ->and(($this->worth)($machine, '2027-01-31'))->toBe(['1000.00', '100.00', '900.00'])
        ->and($this->assets->depreciate('2027-03-30')->entries)->toBe([]);

    expect($this->assets->depreciate('2027-12-31')->entries)->toHaveCount(7)
        ->and(($this->worth)($machine))->toBe(['1000.00', '900.00', '100.00'])
        ->and($this->assets->schedule($machine))->toBe([]);
});

it('loses nothing to rounding', function () {
    $machine = ($this->machine)('100')->straightLine(7)->register();
    $schedule = charges($this->assets->schedule($machine));

    expect(array_column($schedule, 1))->toBe(['14.29', '14.29', '14.28', '14.29', '14.28', '14.29', '14.28'])
        ->and($schedule[6][0])->toBe('2027-07-31');

    $this->books->journal()->on('2027-01-01')->debit('fixed_assets', egp('100'))->credit('main_cash', egp('100'))->post();
    $this->assets->depreciate('2027-12-31');
    expect(($this->worth)($machine)[2])->toBe('0.00');
});

it('leaves out the months that a tiny amount is not enough for', function () {
    $machine = ($this->machine)('0.02')->straightLine(6)->payFrom('main_cash');

    expect(array_sum(array_map(floatval(...), array_column(charges($this->assets->schedule($machine)), 1))))->toBe(0.02)
        ->and($this->assets->schedule($machine))->toHaveCount(2)
        ->and($this->assets->depreciate('2027-12-31')->entries)->toHaveCount(2);
});

it('counts the first month whole, or its days', function (bool $byDay, array $expected, string $last) {
    $builder = ($this->machine)('365', '2027-01-22')->straightLine(12);
    $schedule = charges($this->assets->schedule(($byDay ? $builder->byDay() : $builder)->payFrom('main_cash')));

    expect(array_slice($schedule, 0, 2))->toBe($expected)->and(end($schedule)[0])->toBe($last);
})->with([
    'months' => [false, [['2027-01-31', '30.42'], ['2027-02-28', '30.42']], '2027-12-31'],
    'days' => [true, [['2027-01-31', '10.00'], ['2027-02-28', '28.00']], '2028-01-21'],
]);

it('starts later than the day it was bought', function () {
    $machine = ($this->machine)()->straightLine(12)->startingOn('2027-04-01')->payFrom('main_cash');

    expect($this->assets->depreciate('2027-03-31')->entries)->toBe([])
        ->and($this->assets->depreciate('2027-04-30')->entries)->toHaveCount(1)
        ->and(($this->worth)($machine)[1])->toBe('100.00');
});

it('takes a percentage of what is left, until equal months are faster', function () {
    // 40 % a year: 400 of 1000, 240 of 600 and 144 of 360. Then 216 over 24 months beat 86.
    $machine = ($this->machine)('1000')->decliningBalance('40', 60)->payFrom('main_cash');
    $schedule = charges($this->assets->schedule($machine));
    $perYear = array_map(fn (array $year) => array_sum(array_map(fn (array $charge) => (int) str_replace('.', '', $charge[1]), $year)), array_chunk($schedule, 12));

    expect($schedule)->toHaveCount(60)
        ->and($schedule[0][1])->toBe('33.33')
        ->and($perYear)->toBe([40000, 24000, 14400, 10800, 10800]);
});

it('declines by the day too', function () {
    $machine = ($this->machine)('1000', '2027-01-17')->decliningBalance('36.5', 120)->byDay()->payFrom('main_cash');

    // A thousandth of the cost for every day.
    expect(array_slice(charges($this->assets->schedule($machine)), 0, 3))->toBe([['2027-01-31', '15.00'], ['2027-02-28', '28.00'], ['2027-03-31', '31.00']]);
});

it('never declines below the residual value', function () {
    $machine = ($this->machine)('1000')->decliningBalance('100', 24)->residual(egp('500'))->payFrom('main_cash');
    $this->assets->depreciate('2027-12-31');

    expect(($this->worth)($machine))->toBe(['1000.00', '500.00', '500.00'])
        ->and($machine->movements()->where('kind', MovementKind::Depreciation)->count())->toBe(6);
});

it('starts the percentage again from a new value, without a jump', function () {
    $machine = ($this->machine)('1200')->decliningBalance('50', 120)->payFrom('main_cash');
    $this->assets->revalue($machine, egp('2400'), '2027-06-30');

    // 50 a month until June. Then half of 2400 a year is 100 a month.
    expect(($this->worth)($machine, '2027-06-29')[1])->toBe('250.00')
        ->and(($this->worth)($machine, '2027-06-30'))->toBe(['2400.00', '0.00', '2400.00'])
        ->and(charges($this->assets->schedule($machine))[0])->toBe(['2027-07-31', '100.00']);
});

it('depreciates by what it makes', function () {
    $press = ($this->machine)('1000')->byUnits(3000)->residual(egp('100'))->payFrom('main_cash');
    expect($this->assets->depreciate('2027-12-31')->entries)->toBe([])->and($this->assets->schedule($press))->toBe([]);

    $this->assets->produce($press, 1000, '2027-01-31');
    $this->assets->produce($press, 500, '2027-02-28');
    expect(($this->baseOf)('5260'))->toBe(['450.00'])->and($this->assets->value($press)->units)->toBe(1500);

    $this->assets->change($press, life: 2000);
    $this->assets->produce($press, 500, '2027-03-31');
    expect(($this->worth)($press))->toBe(['1000.00', '900.00', '100.00']);
});

it('counts units that are too few for an amount', function () {
    $press = ($this->machine)('0.01')->byUnits(100)->payFrom('main_cash');
    $this->assets->produce($press, 10, '2027-01-31');

    expect($this->assets->value($press)->units)->toBe(10)->and($press->movements()->get()->last()->entry_id)->toBeNull();
    $this->assets->undo($press);
    expect($this->assets->value($press)->units)->toBe(0);
});

it('keeps the value of land', function () {
    $land = ($this->machine)('5000')->payFrom('main_cash');

    expect($this->assets->depreciate('2027-12-31')->entries)->toBe([])
        ->and($this->assets->schedule($land))->toBe([])
        ->and(($this->worth)($land)[2])->toBe('5000.00');
});

it('takes over an asset from other books', function () {
    $this->books->openingBalances('2027-01-01')->debit('fixed_assets', egp('1000'))->credit('accumulated_depreciation', egp('400'))->post();
    $entries = JournalEntry::query()->count();
    $machine = ($this->machine)('1000')->straightLine(6)->alreadyDepreciated(egp('400'))->register();

    expect(JournalEntry::query()->count())->toBe($entries)
        ->and(($this->worth)($machine))->toBe(['1000.00', '400.00', '600.00'])
        ->and(charges($this->assets->schedule($machine))[0])->toBe(['2027-01-31', '100.00']);

    $press = ($this->machine)('10')->byUnits(100)->alreadyDepreciated(egp('5'), units: 50)->register();
    expect($this->assets->value($press)->units)->toBe(50);
    $this->books->journal()->on('2027-01-01')->debit('fixed_assets', egp('10'))->credit('accumulated_depreciation', egp('5'))->credit('opening_balances', egp('5'))->post();
    $this->assets->produce($press, 25, '2027-01-31');
    expect(($this->worth)($press)[1])->toBe('7.50');
});

it('keeps the value of the day a foreign asset was bought', function (array $value) {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-10');
    $this->books->rates()->set('USD', 'EGP', '60', '2027-01-31');
    $builder = $this->assets->acquire('Press', usd('100'))->on('2027-01-10')->straightLine(10);
    $machine = match ($value[0]) {
        'stored' => $builder,
        'rate' => $builder->rate('48'),
        'object' => $builder->rate(ExchangeRate::of('USD', 'EGP', '48', '2027-01-10')),
        'worth' => $builder->worth(egp('4801')),
    };
    $machine = $machine->payFrom('main_bank');

    expect(($this->worth)($machine)[0])->toBe($value[1]);
    $this->books->revaluation()->post('2027-01-31');
    expect($this->books->balance('1501', '2027-01-31')->base->amount())->toBe($value[1]);

    $this->assets->scrap($machine, '2027-02-10');
    expect($this->books->balance('1501')->in('USD')->isZero())->toBeTrue()->and(($this->baseOf)('1501', '1590', '5290')[2])->not->toBe('0.00');
})->with([[['stored', '5000.00']], [['rate', '4800.00']], [['object', '4800.00']], [['worth', '4801.00']]]);

it('spreads an improvement over the life that is left', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-04-10');
    $machine = ($this->machine)()->straightLine(12)->payFrom('main_cash');
    $this->assets->improve($machine, egp('90'), '2027-04-10', 'main_cash');

    // January to March were missing, so they came first.
    expect(($this->worth)($machine))->toBe(['1290.00', '300.00', '990.00'])
        ->and(charges($this->assets->schedule($machine))[0])->toBe(['2027-04-30', '110.00']);

    $this->assets->improve($machine, usd('9'), '2027-04-10', 'main_cash', '40');
    $this->assets->improve($machine, usd('1.8'), '2027-04-10', 'main_cash');
    expect(($this->worth)($machine)[0])->toBe('1740.00');

    $this->assets->sell($machine, egp('1440'), '2027-04-20', 'main_cash');
    expect(($this->baseOf)('1501', '1590', '4202', '5290'))->toBe(['0.00', '0.00', '0.00', '0.00'])
        ->and($this->books->balance('1501')->in('USD')->isZero())->toBeTrue();
});

it('adds an improvement that a bill posted already', function () {
    $machine = ($this->machine)()->payFrom('main_cash');
    $this->books->journal()->on('2027-02-01')->debit('fixed_assets', egp('100'))->credit('main_cash', egp('100'))->post();
    $this->assets->improve($machine, egp('100'), '2027-02-01');

    expect(($this->worth)($machine)[0])->toBe('1300.00');
});

it('raises a value into equity and takes it away from there first', function () {
    $building = ($this->machine)('1200')->straightLine(12)->payFrom('main_cash');
    $this->assets->revalue($building, egp('1500'), '2027-03-31');

    expect(($this->worth)($building))->toBe(['1500.00', '0.00', '1500.00'])
        ->and(($this->baseOf)('3501', '1590'))->toBe(['600.00', '0.00'])
        ->and($this->assets->value($building)->surplus->amount())->toBe('600.00');

    $this->assets->revalue($building, egp('500'), '2027-03-31');
    expect(($this->baseOf)('3501', '5291'))->toBe(['0.00', '400.00'])
        ->and($this->assets->value($building)->surplus->amount())->toBe('-400.00');

    // The loss is made up for before anything goes to equity again.
    $this->assets->revalue($building, egp('800'), '2027-03-31');
    expect(($this->baseOf)('3501', '5291'))->toBe(['0.00', '100.00']);
    $this->assets->revalue($building, egp('950'), '2027-03-31');
    expect(($this->baseOf)('3501', '5291'))->toBe(['50.00', '0.00'])
        ->and(charges($this->assets->schedule($building))[0])->toBe(['2027-04-30', '105.56']);
});

it('puts a surplus with the retained earnings when the asset goes', function () {
    $building = ($this->machine)('1000')->payFrom('main_cash');
    $this->assets->revalue($building, egp('1500'), '2027-02-01');
    $this->assets->sell($building, egp('1600'), '2027-03-01', 'main_cash');

    expect(($this->baseOf)('1501', '3501', '3201', '4202'))->toBe(['0.00', '0.00', '500.00', '100.00']);
});

it('sells an asset with a gain or a loss', function (string $price, array $results) {
    $machine = ($this->machine)()->straightLine(12)->payFrom('main_cash');
    $sold = $this->assets->sell($machine, egp($price), '2027-06-15', 'main_bank');

    // Five months ended before the sale: 1200 less 500.
    expect(($this->baseOf)('1501', '1590', '4202', '5290'))->toBe(['0.00', '0.00', ...$results])
        ->and($sold->disposed_on->format('Y-m-d'))->toBe('2027-06-15')
        ->and(($this->worth)($machine))->toBe(['0.00', '0.00', '0.00'])
        ->and($this->assets->query()->inUse()->count())->toBe(0)
        ->and($this->assets->depreciate('2027-12-31')->entries)->toBe([])
        ->and($this->assets->schedule($sold))->toBe([]);
})->with(['gain' => ['1000', ['300.00', '0.00']], 'loss' => ['400', ['0.00', '300.00']], 'neither' => ['700', ['0.00', '0.00']]]);

it('meets the invoice of a sale on the asset_disposals role', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-02-01');
    $machine = ($this->machine)('1000')->payFrom('main_cash');
    $this->assets->sell($machine, usd('30'), '2027-02-01');
    $this->books->journal()->on('2027-02-01')->debit('main_bank', usd('34.20'))->credit('asset_disposals', usd('30'))->credit('vat_output', usd('4.20'))->post();

    expect(($this->baseOf)('1580', '4202'))->toBe(['0.00', '500.00']);
});

it('counts the days up to a sale', function () {
    $machine = ($this->machine)('365')->straightLine(12)->byDay()->payFrom('main_cash');
    $this->assets->sell($machine, egp('300'), '2027-02-10', 'main_cash');

    expect(($this->baseOf)('5260', '5290'))->toBe(['41.00', '24.00']);
});

it('throws an asset away', function () {
    $machine = ($this->machine)()->straightLine(12)->dimensions([])->payFrom('main_cash');
    $this->assets->scrap($machine, '2027-01-31');

    expect(($this->baseOf)('5260', '5290', '1501'))->toBe(['100.00', '1100.00', '0.00']);
});

it('puts the depreciation on its cost center', function () {
    $this->books->dimensions()->create('cost_center', 'Cost center');
    foreach (['A', 'B'] as $code) {
        $this->books->dimensions()->addValue('cost_center', $code, $code);
    }
    $machine = ($this->machine)()->straightLine(12)->dimensions(['cost_center' => 'A'])->payFrom('main_cash');
    $this->assets->depreciate('2027-01-31');
    $this->assets->change($machine, dimensions: ['cost_center' => ['A' => 1, 'B' => 1]]);
    $this->assets->depreciate('2027-02-28');
    $summary = $this->books->reports()->dimensionSummary('cost_center', '2027-01-01', '2027-12-31')->toArray();

    expect(json_encode($summary))->toContain('150.00')->toContain('50.00')
        ->and(fn () => $this->assets->change($machine, dimensions: ['cost_center' => 'X']))->toThrow(DimensionNotFound::class);
});

it('changes what is still to come, and nothing before', function () {
    $this->books->accounts()->create('5261', 'Depreciation of machines', AccountType::Expense, parent: '5200');
    $machine = ($this->machine)()->straightLine(12)->payFrom('main_cash');
    $this->assets->depreciate('2027-02-28');
    $changed = $this->assets->change($machine, life: 22, residual: egp('200'), expenseAccount: $this->books->account('5261'));
    $this->assets->depreciate('2027-03-31');

    // 1000 are left, 200 of them stay, over 20 months.
    expect($changed->ends_on->format('Y-m-d'))->toBe('2028-10-31')
        ->and(($this->baseOf)('5260', '5261'))->toBe(['200.00', '40.00']);

    $fast = ($this->machine)()->decliningBalance('10', 120)->payFrom('main_cash');
    $fast = $this->assets->change($fast, percent: '20');
    expect(charges($this->assets->schedule($fast))[0][1])->toBe('20.00');
});

it('takes back the last thing that happened, one after the other', function () {
    $machine = ($this->machine)()->straightLine(12)->payFrom('main_cash');
    $this->assets->revalue($machine, egp('2200'), '2027-01-31');
    $this->assets->sell($machine, egp('100'), '2027-02-10', 'main_cash');

    $machine = $this->assets->undo($machine);
    expect($machine->disposed_on)->toBeNull()->and(($this->worth)($machine))->toBe(['2200.00', '0.00', '2200.00']);
    $machine = $this->assets->undo($machine, '2027-03-01');
    expect(($this->worth)($machine))->toBe(['1200.00', '100.00', '1100.00'])
        ->and(($this->worth)($machine, '2027-02-28'))->toBe(['2200.00', '0.00', '2200.00'])
        ->and($this->books->balance('1501', '2027-02-28')->base->amount())->toBe('2200.00');
    $this->assets->undo($machine);
    expect(($this->worth)($machine)[1])->toBe('0.00');
    $machine = $this->assets->undo($machine);

    expect(($this->baseOf)('1501', '1590', '3501', '5260', '1101'))->toBe(['0.00', '0.00', '0.00', '0.00', '0.00'])
        ->and($machine->disposed_on)->not->toBeNull()
        ->and($machine->movements()->count())->toBe(4)
        ->and(fn () => $this->assets->undo($machine))->toThrow(InvalidAsset::class, 'nothing is left to take back');
});

it('posts a month again that was taken back', function () {
    $machine = ($this->machine)()->straightLine(12)->payFrom('main_cash');
    $this->assets->depreciate('2027-02-28');
    $this->assets->undo($machine);

    expect($this->assets->depreciate('2027-02-28')->entries)->toHaveCount(1)->and(($this->baseOf)('5260'))->toBe(['200.00']);
});

it('only reverses its entries through the asset', function () {
    $machine = ($this->machine)()->payFrom('main_cash');
    $entry = $machine->movements()->first()->entry;

    expect(fn () => $this->books->reverse($entry))->toThrow(InvalidReversal::class, 'belongs to [FA-000001], which still stands');
});

it('refuses what cannot be an asset', function (Closure $act, string $message) {
    expect(fn () => $act->bindTo($this)())->toThrow(InvalidAsset::class, $message)
        ->and(Asset::query()->count())->toBeLessThan(2)
        ->and(($this->baseOf)('1501'))->toBe(['0.00']);
})->with([
    'no name' => [fn () => $this->assets->acquire(' ', egp('1'))->on('2027-01-01')->register(), 'its name must have 1 to 191 characters'],
    'long number' => [fn () => ($this->machine)()->number(str_repeat('x', 101))->register(), 'its number must have 1 to 100 characters'],
    'no cost' => [fn () => ($this->machine)('0')->register(), 'its cost must be above zero'],
    'too much residual' => [fn () => ($this->machine)()->straightLine(1)->residual(egp('1201'))->register(), 'must be in EGP, and not more than it is worth now'],
    'residual in dollars' => [fn () => ($this->machine)()->straightLine(1)->residual(usd('1'))->register(), 'must be in EGP, and not more than it is worth now'],
    'negative residual' => [fn () => ($this->machine)()->straightLine(1)->residual(egp('-1'))->register(), 'must be in EGP, and not more than it is worth now'],
    'no life' => [fn () => ($this->machine)()->straightLine(0)->register(), 'its life must be 1 to 1200 months'],
    'endless life' => [fn () => ($this->machine)()->straightLine(1201)->register(), 'its life must be 1 to 1200 months'],
    'no units' => [fn () => ($this->machine)()->byUnits(0)->register(), 'it has no units left to make'],
    'percentage of zero' => [fn () => ($this->machine)()->decliningBalance('0', 12)->register(), 'the percentage must be above 0 and at most 100'],
    'percentage too high' => [fn () => ($this->machine)()->decliningBalance('100.1', 12)->register(), 'the percentage must be above 0 and at most 100'],
    'percentage of words' => [fn () => ($this->machine)()->decliningBalance('ten', 12)->register(), 'the percentage must be above 0 and at most 100'],
    'percentage too long' => [fn () => ($this->machine)()->decliningBalance('1.'.str_repeat('0', 30), 12)->register(), 'the percentage must be above 0 and at most 100'],
    'old depreciation of a new one' => [fn () => ($this->machine)()->alreadyDepreciated(egp('1'))->payFrom('main_cash'), 'was not depreciated before. Register it instead'],
    'more depreciation than cost' => [fn () => ($this->machine)()->alreadyDepreciated(egp('1201'))->register(), 'must be in EGP, and not more than its cost'],
    'depreciation in dollars' => [fn () => ($this->machine)()->alreadyDepreciated(usd('1'))->register(), 'must be in EGP, and not more than its cost'],
    'negative depreciation' => [fn () => ($this->machine)()->alreadyDepreciated(egp('-1'))->register(), 'must be in EGP, and not more than its cost'],
    'units without a use' => [fn () => ($this->machine)()->alreadyDepreciated(egp('1'), 5)->register(), 'the units it made are wrong'],
    'negative units' => [fn () => ($this->machine)()->byUnits(5)->alreadyDepreciated(egp('1'), -5)->register(), 'the units it made are wrong'],
    'depreciated before it is there' => [fn () => ($this->machine)()->straightLine(12)->startingOn('2026-12-31')->register(), 'it cannot be depreciated before it is there'],
    'rate and worth' => [fn () => $this->assets->acquire('X', usd('1'))->on('2027-01-01')->rate('5')->worth(egp('5'))->register(), 'give either a rate or what it cost in the base currency, not both'],
    'worth of pounds' => [fn () => ($this->machine)()->worth(egp('5'))->register(), 'only a foreign cost is worth something else, above zero and in EGP'],
    'worth in dollars' => [fn () => $this->assets->acquire('X', usd('1'))->on('2027-01-01')->worth(usd('5'))->register(), 'only a foreign cost is worth something else, above zero and in EGP'],
    'worth nothing' => [fn () => $this->assets->acquire('X', usd('1'))->on('2027-01-01')->worth(egp('0'))->register(), 'only a foreign cost is worth something else, above zero and in EGP'],
    'group account' => [fn () => ($this->machine)()->accounts($this->books->account('1500'))->register(), 'Account [1500] is a group or a control account'],
    'control account' => [fn () => ($this->machine)()->accounts(expense: 'accounts_payable')->register(), 'is a group or a control account'],
]);

it('refuses what cannot happen to an asset', function (Closure $act, string $message) {
    $machine = ($this->machine)()->straightLine(3)->payFrom('main_cash');
    $before = ($this->worth)($machine);

    expect(fn () => $act->bindTo($this)($machine))->toThrow(InvalidAsset::class, $message)->and(($this->worth)($machine))->toBe($before);
})->with([
    'before it was bought' => [fn ($machine) => $this->assets->scrap($machine, '2026-12-31'), 'something already happened to it on 2027-01-01'],
    'nothing added' => [fn ($machine) => $this->assets->improve($machine, egp('0'), '2027-02-01'), 'what is added must be above zero'],
    'improved after its life' => [fn ($machine) => $this->assets->improve($machine, egp('5'), '2027-04-01'), 'its life is over. Make that longer first'],
    'units of time' => [fn ($machine) => $this->assets->produce($machine, 5, '2027-02-01'), 'it is not depreciated by units'],
    'value in dollars' => [fn ($machine) => $this->assets->revalue($machine, usd('5'), '2027-01-01'), 'its value must be in EGP and not negative, [5.00 USD] given'],
    'value below zero' => [fn ($machine) => $this->assets->revalue($machine, egp('-5'), '2027-01-01'), 'its value must be in EGP and not negative, [-5.00 EGP] given'],
    'same value' => [fn ($machine) => $this->assets->revalue($machine, egp('1200'), '2027-01-01'), 'it is worth that already'],
    'price of zero' => [fn ($machine) => $this->assets->sell($machine, egp('0'), '2027-01-01'), 'its price must be above zero'],
    'percentage of equal months' => [fn ($machine) => $this->assets->change($machine, percent: '5'), 'only a declining balance has a percentage'],
    'life that is over' => [fn ($machine) => [$this->assets->change($machine, life: 0)], 'its life must be 1 to 1200 months'],
    'undone too early' => [fn ($machine) => $this->assets->undo($machine, '2026-12-31'), 'it only happened on 2027-01-01'],
]);

it('refuses what comes too late or is too much', function () {
    $machine = ($this->machine)()->straightLine(12)->residual(egp('600'))->payFrom('main_cash');
    expect(fn () => $this->assets->revalue($machine, egp('599'), '2027-01-10'))->toThrow(InvalidAsset::class, 'would be below what it is worth at the end');

    $this->assets->depreciate('2027-03-31');
    expect(fn () => $this->assets->change($machine, life: 2))->toThrow(InvalidAsset::class, 'its life would have ended already');

    $land = ($this->machine)()->payFrom('main_cash');
    expect(fn () => $this->assets->change($land, life: 5))->toThrow(InvalidAsset::class, 'it is not depreciated');

    $press = ($this->machine)()->byUnits(10)->payFrom('main_cash');
    expect(fn () => $this->assets->produce($press, 0, '2027-01-31'))->toThrow(InvalidAsset::class, 'the units must be above zero')
        ->and(fn () => $this->assets->produce($press, 11, '2027-01-31'))->toThrow(InvalidAsset::class, 'it only has 10 units left. Make its life longer first');

    $this->assets->scrap($land, '2027-02-01');
    expect(fn () => $this->assets->scrap($land, '2027-02-01'))->toThrow(InvalidAsset::class, 'it is gone since 2027-02-01');
});

it('gives nothing new to an asset whose life is over, until that is longer', function (Closure $act, string $left) {
    $machine = ($this->machine)()->straightLine(2)->residual(egp('200'))->payFrom('main_cash');
    $this->assets->depreciate('2027-02-28');
    $before = ($this->worth)($machine);

    expect(fn () => $act->bindTo($this)($machine))->toThrow(InvalidAsset::class, 'its life is over. Make that longer first')
        ->and(($this->worth)($machine))->toBe($before);

    $this->assets->change($machine, life: 4);
    $act->bindTo($this)($machine);
    $this->assets->depreciate('2027-12-31');
    expect(($this->worth)($machine)[2])->toBe($left);
})->with([
    'an addition' => [fn (Asset $machine) => $this->assets->improve($machine, egp('100'), '2027-03-01', 'main_cash'), '200.00'],
    'a new value' => [fn (Asset $machine) => $this->assets->revalue($machine, egp('500'), '2027-03-01'), '200.00'],
    'less at the end' => [fn (Asset $machine) => $this->assets->change($machine, residual: egp('50')), '50.00'],
]);

it('gives a number only once', function () {
    ($this->machine)()->number('FA-000001')->payFrom('main_cash');

    expect(fn () => ($this->machine)()->number('FA-000001')->payFrom('main_cash'))->toThrow(InvalidAsset::class, 'there already is one with number [FA-000001]')
        ->and(($this->machine)()->payFrom('main_cash')->number)->toBe('FA-000002');
});

it('buys only once for the same key', function () {
    $buy = fn (string $cost = '1200') => ($this->machine)($cost)->idempotencyKey('k')->payFrom('main_cash');
    $first = $buy();

    expect($buy()->is($first))->toBeTrue()
        ->and(($this->baseOf)('1501'))->toBe(['1200.00'])
        ->and(fn () => $buy('5'))->toThrow(IdempotencyConflict::class);
});

it('does not let one asset hold up the others', function () {
    $this->books->accounts()->create('5261', 'Closed', AccountType::Expense, parent: '5200');
    $bad = ($this->machine)()->straightLine(12)->accounts(expense: $this->books->account('5261'))->payFrom('main_cash');
    $good = ($this->machine)()->straightLine(12)->payFrom('main_cash');
    $this->books->accounts()->update('5261', ['is_active' => false]);

    $run = $this->assets->depreciate('2027-02-28');
    expect($run->entries)->toHaveCount(2)
        ->and($run->failures)->toHaveCount(1)
        ->and($run->failures[0]->source->is($bad))->toBeTrue()
        ->and($run->failures[0]->day->format('Y-m-d'))->toBe('2027-01-31')
        ->and(($this->worth)($good)[1])->toBe('200.00');

    $this->artisan('accounting:recurring', ['--until' => '2027-03-31'])
        ->expectsOutputToContain('[ACME] posted 1 months of depreciation.')
        ->expectsOutputToContain('[ACME] Machine, 2027-01-31:')
        ->assertFailed();
});

it('does not post into a closed month', function () {
    $machine = ($this->machine)()->straightLine(12)->payFrom('main_cash');
    setPeriodStatus($this->books->periods()->on('2027-01-15'), 'closed');

    expect($this->assets->depreciate('2027-02-28')->failures[0]->reason)->toBeInstanceOf(PeriodClosed::class)
        ->and(fn () => $this->assets->scrap($machine, '2027-02-10'))->toThrow(PeriodClosed::class)
        ->and(($this->worth)($machine)[1])->toBe('0.00');
});

it('lists every asset and what is left of it', function () {
    $machine = ($this->machine)()->straightLine(12)->category('Machines')->payFrom('main_cash');
    $gone = ($this->machine)('50')->payFrom('main_cash');
    $this->assets->depreciate('2027-02-28');
    $this->assets->scrap($gone, '2027-02-28');
    $register = $this->assets->register('2027-01-31');

    expect($register->rows)->toHaveCount(2)
        ->and($this->assets->register('2027-02-28')->toArray())->toBe([
            'currency' => 'EGP', 'as_of' => '2027-02-28',
            'rows' => [['number' => $machine->number, 'name' => 'Machine', 'category' => 'Machines', 'cost' => '1200.00', 'depreciation' => '200.00', 'book_value' => '1000.00']],
            'cost' => '1200.00', 'depreciation' => '200.00', 'book_value' => '1000.00',
        ])
        ->and(json_encode($this->assets->register('2027-02-28')))->toBe(json_encode($this->assets->register('2027-02-28')->toArray()))
        ->and($this->assets->register('2027-02-28')->toCsv())->toBe("number,name,category,cost,depreciation,book_value\nFA-000001,Machine,Machines,1200.00,200.00,1000.00\n");

    $this->travelTo('2027-01-10');
    expect($this->assets->register()->asOf->format('Y-m-d'))->toBe('2027-01-10')->and($this->assets->depreciate()->entries)->toBe([]);
});

it('stays with its own entity, and works only when the feature is on', function () {
    $machine = ($this->machine)()->payFrom('main_cash');
    $other = Books::open('OTHER')->assets();
    expect(fn () => $other->scrap($machine, '2027-02-01'))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->value($machine))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->schedule($machine))->toThrow(EntityMismatch::class);

    $this->books->features()->disable('fixed_assets');
    foreach ([
        fn () => ($this->machine)()->register(),
        fn () => $this->assets->improve($machine, egp('1'), '2027-02-01'),
        fn () => $this->assets->revalue($machine, egp('1'), '2027-02-01'),
        fn () => $this->assets->change($machine),
        fn () => $this->assets->produce($machine, 1, '2027-02-01'),
        fn () => $this->assets->depreciate('2027-02-01'),
    ] as $act) {
        expect($act)->toThrow(FeatureDisabled::class);
    }

    // What is there can still go.
    $this->assets->scrap($machine, '2027-02-01');
    $this->artisan('accounting:recurring', ['entity' => 'ACME'])->expectsOutputToContain('[ACME] does not use months of depreciation.');
});

it('needs no rate for pounds', function () {
    expect(fn () => ($this->machine)()->rate('2')->payFrom('main_cash'))->toThrow(InvalidExchangeRate::class);
});

it('keeps the accounts of an asset, and a trail of what happened', function () {
    $this->books->accounts()->create('5261', 'Machines', AccountType::Expense, parent: '5200');
    $machine = ($this->machine)()->straightLine(12)->accounts(expense: $this->books->account('5261'))->payFrom('main_cash');
    $this->assets->revalue($machine, egp('5'), '2027-01-01');
    $this->assets->undo($machine);

    expect(fn () => $this->books->accounts()->delete('5261'))->toThrow(AccountInUse::class)
        ->and(AuditEvent::query()->where('event', 'like', 'asset.%')->orderBy('id')->pluck('event')->all())->toBe(['asset.added', 'asset.revalued', 'asset.undone']);
});
