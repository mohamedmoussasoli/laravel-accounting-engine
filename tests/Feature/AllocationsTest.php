<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Closing\Models\Allocation;
use MohamedMoussaSoli\Accounting\Closing\SharedCost;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionInUse;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionRequired;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDependency;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAllocation;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoney;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $this->books->features()->enable('allocations');
    $dimensions = $this->books->dimensions();
    $dimensions->create('cost_center', 'Cost center');
    $dimensions->create('project', 'Project');
    $dimensions->addValue('project', 'P1', 'Tower');
    $dimensions->addValue('cost_center', 'OFFICE', 'Head office', group: true);

    foreach (['HR' => 'OFFICE', 'IT' => 'OFFICE', 'A' => null, 'B' => null, 'C' => null] as $code => $parent) {
        $dimensions->addValue('cost_center', $code, $code, parent: $parent);
    }

    $this->allocations = $this->books->allocations();
    $this->office = fn (array $to = ['A' => 60, 'B' => 40]): Allocation => $this->allocations->create('Office', ['5200'], 'cost_center', 'OFFICE', $to);
    $this->spend = fn (string $amount, string|array|null $center, string $on = '2027-01-10', string $account = 'rent_expense'): JournalEntry => $this->books->journal()->on($on)
        ->debit($account, egp($amount), dimensions: $center === null ? [] : ['cost_center' => $center])->credit('main_cash', egp($amount))->post();
    $this->january = fn (Allocation $allocation, mixed ...$more): ?JournalEntry => $this->allocations->post($allocation, '2027-01-01', '2027-01-31', ...$more);
});

afterEach(fn () => expect($this->books->verifier()->problems())->toBe([]));

/** @return array<string, string> what every cost center has of an account group, without the empty ones */
function centers(string $account = '5200'): array
{
    $reader = test()->allocations->create(uniqid('reader'), [$account], 'cost_center', null, ['A' => 1]);
    $found = [];

    foreach (['HR', 'IT', 'A', 'B', 'C'] as $code) {
        $reader->update(['from_value_id' => test()->books->dimensions()->value('cost_center', $code)->id]);
        $costs = test()->allocations->preview($reader->fresh(), '2027-01-01', '2027-12-31');
        $sum = array_sum(array_map(fn (SharedCost $cost) => $cost->amount->minor, $costs));

        if ($sum !== 0) {
            $found[$code] = number_format($sum / 100, 2, '.', '');
        }
    }

    return $found;
}

it('moves shared costs to the centers that use them, and nothing else', function () {
    ($this->spend)('100', 'HR');
    ($this->spend)('33.33', 'IT', account: 'general_expense');
    ($this->spend)('50', 'A');
    ($this->spend)('7', null);
    $entry = ($this->january)(($this->office)());

    expect($entry->entry_date->format('Y-m-d'))->toBe('2027-01-31')
        ->and($entry->memo)->toBe('Office')
        ->and($entry->source->name)->toBe('Office')
        ->and(centers())->toBe(['A' => '130.00', 'B' => '53.33'])
        ->and($this->books->balance('5210')->base->amount())->toBe('157.00');
});

it('only moves what was added since', function () {
    $office = ($this->office)();
    ($this->spend)('100', 'HR');
    ($this->january)($office);
    expect(($this->january)($office))->toBeNull();

    ($this->spend)('10', 'HR', '2027-01-05');
    ($this->january)($office);
    expect(centers())->toBe(['A' => '66.00', 'B' => '44.00']);

    // A reversal gives the costs back, and they can be moved again.
    $this->books->reverse(JournalEntry::query()->latest('id')->first());
    expect(centers())->toBe(['HR' => '10.00', 'A' => '60.00', 'B' => '40.00'])
        ->and(($this->january)($office))->not->toBeNull();
});

it('leaves other days alone', function () {
    ($this->spend)('10', 'HR', '2027-01-31');
    ($this->spend)('5', 'HR', '2027-02-01');
    ($this->january)(($this->office)());

    expect(centers())->toBe(['HR' => '5.00', 'A' => '6.00', 'B' => '4.00']);
});

it('shares costs without a value', function () {
    ($this->spend)('100', null);
    ($this->spend)('30', 'A');
    $rest = $this->allocations->create('Rest', ['5210'], 'cost_center', null, ['A' => 1, 'B' => 1, 'C' => 1]);
    [$cost] = $this->allocations->preview($rest, '2027-01-01', '2027-01-31');
    ($this->january)($rest);

    expect([$cost->account->code, $cost->value, $cost->amount->amount()])->toBe(['5210', null, '100.00'])
        ->and(centers())->toBe(['A' => '63.34', 'B' => '33.33', 'C' => '33.33'])
        ->and(($this->january)($rest))->toBeNull();
});

it('shares revenue and refunds on their own side', function () {
    $this->books->journal()->on('2027-01-10')->debit('main_cash', egp('90'))->credit('sales_revenue', egp('90'), dimensions: ['cost_center' => 'HR'])->post();
    ($this->january)($this->allocations->create('Sales', ['4101'], 'cost_center', 'HR', ['A' => 2, 'B' => 1]));

    expect(centers('4101'))->toBe(['A' => '-60.00', 'B' => '-30.00'])
        ->and($this->books->balance('4101')->base->amount())->toBe('90.00');
});

it('clears two places that hold opposite amounts', function () {
    ($this->spend)('40', 'HR');
    $this->books->journal()->on('2027-01-11')->debit('main_cash', egp('40'))->credit('rent_expense', egp('40'), dimensions: ['cost_center' => 'IT'])->post();
    $entry = ($this->january)(($this->office)());

    expect($entry->lines()->count())->toBe(2)->and(centers())->toBe([]);
});

it('keeps to the base currency', function () {
    $this->books->journal()->on('2027-01-10')->debit('rent_expense', usd('10'), rate: '48.335', dimensions: ['cost_center' => 'HR'])->credit('main_bank', usd('10'), rate: '48.335')->post();
    ($this->january)(($this->office)(['A' => 1, 'B' => 1]));

    expect(centers())->toBe(['A' => '241.68', 'B' => '241.67'])->and($this->books->balance('5210')->base->amount())->toBe('483.35');
});

it('can use other ratios, once or from now on', function () {
    $office = ($this->office)();
    ($this->spend)('100', 'HR');
    ($this->january)($office, ['C' => '12.5', 'A' => '37.5']);
    expect(centers())->toBe(['A' => '75.00', 'C' => '25.00']);

    ($this->spend)('100', 'HR');
    ($this->january)($this->allocations->change($office, ['B' => 1]));
    expect(centers())->toBe(['A' => '75.00', 'B' => '100.00', 'C' => '25.00'])
        ->and(AuditEvent::query()->where('event', 'allocation.changed')->sole()->payload)->toEqual(['name' => 'Office', 'to' => ['B' => '1']]);
});

it('gives the accounts the other dimensions they ask for', function () {
    ($this->spend)('100', 'HR');
    $this->books->dimensions()->require('5210', 'project');
    $office = ($this->office)();

    expect(fn () => ($this->january)($office))->toThrow(DimensionRequired::class)
        ->and(($this->january)($office, dimensions: ['project' => 'P1'])->isPosted())->toBeTrue();
});

it('posts to closed periods only as far as they allow', function () {
    ($this->spend)('100', 'HR');
    ($this->spend)('10', 'HR', '2027-12-31');
    $office = ($this->office)();
    setPeriodStatus($this->books->periods()->on('2027-01-01'), 'soft_closed');

    expect(fn () => ($this->january)($office))->toThrow(PeriodClosed::class)
        ->and(($this->january)($office, allowSoftClosed: true)->isPosted())->toBeTrue();

    $adjusting = $this->allocations->post($office, '2027-12-01', '2027-12-31', adjusting: true);
    expect($adjusting->is_adjusting)->toBeTrue()->and($adjusting->period->is_adjusting)->toBeTrue();
});

it('ignores the closing of the year', function () {
    ($this->spend)('100', null);
    $rest = $this->allocations->create('Rest', ['5210'], 'cost_center', null, ['A' => 1]);
    $year = $this->books->periods()->on('2027-01-01')->fiscalYear;
    $this->books->yearEnd()->close($year);
    $before = $this->allocations->preview($rest, '2027-01-01', '2027-12-31');
    $this->books->yearEnd()->reopen($year->fresh(), 'late bill');

    expect($before[0]->amount->amount())->toBe('100.00')
        ->and($this->allocations->preview($rest, '2027-01-01', '2027-12-31')[0]->amount->amount())->toBe('100.00');
});

it('refuses what cannot be allocated', function (Closure $act, string $exception, string $message) {
    expect(fn () => $act->bindTo($this)())->toThrow($exception, $message);
})->with([
    'no name' => [fn () => $this->allocations->create(' ', ['5200'], 'cost_center', null, ['A' => 1]), InvalidAllocation::class, '1 to 191'],
    'a long name' => [fn () => $this->allocations->create(str_repeat('ع', 192), ['5200'], 'cost_center', null, ['A' => 1]), InvalidAllocation::class, '1 to 191'],
    'no accounts' => [fn () => $this->allocations->create('X', [], 'cost_center', null, ['A' => 1]), InvalidAllocation::class, 'at least one account'],
    'an unknown account' => [fn () => $this->allocations->create('X', ['9999'], 'cost_center', null, ['A' => 1]), AccountNotFound::class, '9999'],
    'a balance sheet account' => [fn () => $this->allocations->create('X', ['1100'], 'cost_center', null, ['A' => 1]), InvalidAllocation::class, '[1100] is not'],
    'no targets' => [fn () => ($this->office)([]), InvalidAllocation::class, 'at least one value'],
    'a target that is a group' => [fn () => $this->allocations->create('X', ['5200'], 'cost_center', null, ['OFFICE' => 1]), InvalidAllocation::class, 'is a group'],
    'a target where it comes from' => [fn () => ($this->office)(['A' => 1, 'HR' => 1]), InvalidAllocation::class, 'come from'],
    'an unknown target' => [fn () => ($this->office)(['X' => 1]), DimensionNotFound::class, '[X]'],
    'a bad ratio' => [fn () => ($this->office)(['A' => 'half']), InvalidMoney::class, 'ratio'],
    'ratios of zero' => [fn () => ($this->office)(['A' => 0]), InvalidMoney::class, 'ratio'],
    'other ratios to where it comes from' => [fn () => ($this->january)(tap(($this->office)(), fn () => ($this->spend)('1', 'HR')), ['HR' => 1]), InvalidAllocation::class, 'come from'],
    'an end before the start' => [fn () => $this->allocations->preview(($this->office)(), '2027-02-01', '2027-01-31'), InvalidAllocation::class, 'after it ends'],
]);

it('has a name of its own in every entity', function () {
    $office = ($this->office)();
    $other = Books::open('OTHER')->allocations();

    expect(fn () => ($this->office)())->toThrow(InvalidAllocation::class, 'already is')
        ->and($this->allocations->query()->sole()->is($office))->toBeTrue()
        ->and($other->query()->exists())->toBeFalse()
        ->and(fn () => $other->preview($office, '2027-01-01', '2027-01-31'))->toThrow(EntityMismatch::class);
});

it('keeps the accounts and centers it needs', function () {
    $this->allocations->create('Office', [$this->books->accounts()->create('5298', 'Garden', AccountType::Expense, '5200')], 'cost_center', 'HR', ['A' => 1]);

    expect(fn () => $this->books->accounts()->delete('5298'))->toThrow(AccountInUse::class)
        ->and(fn () => $this->books->dimensions()->deleteValue('cost_center', 'A'))->toThrow(DimensionInUse::class)
        ->and(fn () => $this->books->dimensions()->deleteValue('cost_center', 'HR'))->toThrow(DimensionInUse::class);

    $this->books->dimensions()->deleteValue('cost_center', 'B');
    expect(fn () => $this->books->dimensions()->value('cost_center', 'B'))->toThrow(DimensionNotFound::class);
});

it('needs its feature, and dimensions', function () {
    $office = ($this->office)();
    expect(fn () => $this->books->features()->disable('dimensions'))->toThrow(FeatureDependency::class);

    $this->books->features()->disable('allocations');
    expect(fn () => ($this->office)())->toThrow(FeatureDisabled::class)
        ->and(fn () => ($this->january)($office))->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->allocations->change($office, ['A' => 1]))->toThrow(FeatureDisabled::class);
});

it('works with allocations of a list', function () {
    ($this->office)();
    $this->allocations->create('Rest', ['5200'], 'cost_center', null, ['A' => 1]);
    ($this->spend)('100', 'HR');

    foreach ($this->allocations->query()->orderBy('id')->get() as $index => $allocation) {
        expect($this->allocations->preview($allocation, '2027-01-01', '2027-01-31'))->toHaveCount($index === 0 ? 1 : 0)
            ->and($this->allocations->change($this->allocations->query()->orderBy('id')->get()[$index], ['B' => 1])->targets()->count())->toBe(1);
    }
});
