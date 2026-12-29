<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Closing\DeferralKind;
use MohamedMoussaSoli\Accounting\Closing\Models\Deferral;
use MohamedMoussaSoli\Accounting\Closing\Models\DeferralPart;
use MohamedMoussaSoli\Accounting\Closing\Spread;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDeferral;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $this->deferrals = $this->books->deferrals();
    $this->insurance = fn (string $amount = '1200', string $to = '2027-12-31', mixed ...$more): Deferral => $this->deferrals->create('Insurance', DeferralKind::PrepaidExpense, 'rent_expense', egp($amount), '2027-01-01', $to, ...$more);
    $this->baseOf = fn (string $code) => $this->books->balance($code)->base->amount();
});

afterEach(fn () => expect($this->books->verifier()->problems())->toBe([]));

/** @return list<array{string, int}> */
function partsOf(Deferral $deferral): array
{
    return $deferral->parts()->get()->map(fn (DeferralPart $part) => [$part->falls_on->format('Y-m-d'), $part->amount])->all();
}

it('moves a prepaid expense month by month, down to exactly zero', function () {
    $this->books->journal()->on('2027-01-01')->debit('prepaid_expenses', egp('1000'))->credit('main_cash', egp('1000'))->post();
    $insurance = ($this->insurance)('1000');
    $run = $this->deferrals->run('2027-03-30');

    expect($run->entries)->toHaveCount(2)
        ->and($run->failures)->toBe([])
        ->and($run->waiting())->toBe([])
        ->and($run->entries[1]->entry_date->format('Y-m-d'))->toBe('2027-02-28')
        ->and($run->entries[1]->memo)->toBe('Insurance, 2 of 12')
        ->and($run->entries[1]->source->is($insurance))->toBeTrue()
        ->and(($this->baseOf)('5210'))->toBe('166.68')
        ->and($this->deferrals->outstanding($insurance)->amount())->toBe('833.32')
        ->and($this->deferrals->run('2027-03-30')->entries)->toBe([]);

    $this->deferrals->run('2027-12-31');

    expect(($this->baseOf)('1401'))->toBe('0.00')
        ->and(($this->baseOf)('5210'))->toBe('1000.00')
        ->and($this->deferrals->outstanding($insurance)->isZero())->toBeTrue();
});

it('posts every kind to its own side', function (DeferralKind $kind, string $account, string $holding, string $onAccount, string $onHolding) {
    $this->deferrals->create('X', $kind, $account, egp('300'), '2027-01-01', '2027-03-31');
    $this->deferrals->run('2027-01-31');

    $code = fn (string $role): string => $this->books->roles()->resolve($role)->code;
    [$first, $second] = [$this->books->balance($code($account))->base->amount(), $this->books->balance($code($holding))->base->amount()];
    $entry = JournalEntry::query()->sole();

    expect([$first, $second])->toBe([$onAccount, $onHolding])
        ->and($entry->lines()->orderBy('id')->first()->debit)->toBe(10000);
})->with([
    'prepaid expense' => [DeferralKind::PrepaidExpense, 'rent_expense', 'prepaid_expenses', '100.00', '-100.00'],
    'deferred revenue' => [DeferralKind::DeferredRevenue, 'sales_revenue', 'deferred_revenue', '100.00', '-100.00'],
    'accrued expense' => [DeferralKind::AccruedExpense, 'rent_expense', 'accrued_expenses', '100.00', '100.00'],
    'accrued revenue' => [DeferralKind::AccruedRevenue, 'sales_revenue', 'accrued_revenue', '100.00', '100.00'],
]);

it('spreads by months or by days', function (string $from, string $to, Spread $spread, array $parts) {
    $deferral = $this->deferrals->create('X', DeferralKind::PrepaidExpense, 'rent_expense', egp('100'), $from, $to, $spread);

    expect(partsOf($deferral))->toBe($parts);
})->with([
    'one month' => ['2027-01-01', '2027-01-31', Spread::Monthly, [['2027-01-31', 10000]]],
    'months from the middle' => ['2027-01-15', '2027-04-14', Spread::Monthly, [['2027-02-14', 3334], ['2027-03-14', 3333], ['2027-04-14', 3333]]],
    'months from the 31st' => ['2027-01-31', '2027-03-30', Spread::Monthly, [['2027-02-27', 5000], ['2027-03-30', 5000]]],
    'days of parts of months' => ['2027-01-22', '2027-03-10', Spread::Daily, [['2027-01-31', 2084], ['2027-02-28', 5833], ['2027-03-10', 2083]]],
    'one day' => ['2027-01-22', '2027-01-22', Spread::Daily, [['2027-01-22', 10000]]],
]);

it('leaves out months that a tiny amount does not reach', function () {
    expect(partsOf(($this->insurance)('0.02')))->toBe([['2027-01-31', 1], ['2027-02-28', 1]]);
});

it('keeps the value of the day a foreign amount was paid', function (array $value, string $base) {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-01');
    $this->deferrals->create('Licence', DeferralKind::PrepaidExpense, 'rent_expense', usd('100'), '2027-01-01', '2027-03-31', ...$value);
    $this->books->rates()->set('USD', 'EGP', '60', '2027-02-28');
    $this->deferrals->run('2027-03-31');

    expect(($this->baseOf)('5210'))->toBe($base)
        ->and(($this->baseOf)('1401'))->toBe("-{$base}")
        ->and($this->books->balance('1401')->in('USD')->amount())->toBe('-100.00');
})->with([
    'the stored rate' => [[], '5000.00'],
    'a rate' => [['rate' => '48.335'], '4833.50'],
    'an exchange rate' => [fn () => ['rate' => ExchangeRate::of('USD', 'EGP', '49', '2027-01-01')], '4900.00'],
    'a base amount' => [['base' => egp('4999.99')], '4999.99'],
]);

it('values an accrual at the rate of its own day', function () {
    $accrual = $this->deferrals->create('Interest', DeferralKind::AccruedExpense, 'rent_expense', usd('20'), '2027-01-01', '2027-02-28');
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-31');
    $this->books->rates()->set('USD', 'EGP', '60', '2027-02-28');
    $this->deferrals->run('2027-02-28');

    expect($accrual->base_amount)->toBeNull()->and(($this->baseOf)('5210'))->toBe('1100.00');
});

it('goes on with the others when one fails', function () {
    $interest = $this->deferrals->create('Interest', DeferralKind::AccruedExpense, 'rent_expense', usd('20'), '2027-01-01', '2027-02-28');
    ($this->insurance)();
    $run = $this->deferrals->run('2027-02-28');

    expect($run->entries)->toHaveCount(2)
        ->and($run->failures)->toHaveCount(1)
        ->and($run->failures[0]->source->is($interest))->toBeTrue()
        ->and($run->failures[0]->day->format('Y-m-d'))->toBe('2027-01-31')
        ->and($run->failures[0]->reason)->toBeInstanceOf(ExchangeRateNotFound::class);

    setPeriodStatus($this->books->periods()->on('2027-03-01'), 'closed');
    expect(collect($this->deferrals->run('2027-03-31')->failures)->map(fn ($failure) => $failure->reason::class)->all())->toEqualCanonicalizing([ExchangeRateNotFound::class, PeriodClosed::class]);
});

it('runs up to today', function () {
    ($this->insurance)();
    $this->travelTo('2027-02-28 10:00');

    expect($this->deferrals->run()->entries)->toHaveCount(2);
});

it('can end early', function () {
    $insurance = ($this->insurance)();
    $this->deferrals->run('2027-02-28');
    $rest = $this->deferrals->finish($insurance, '2027-03-15');

    expect($rest->memo)->toBe('Insurance, the rest')
        ->and($rest->totalMoney()->amount())->toBe('1000.00')
        ->and($this->deferrals->run('2027-12-31')->entries)->toBe([])
        ->and($this->deferrals->outstanding($insurance)->isZero())->toBeTrue()
        ->and(fn () => $this->deferrals->finish($insurance, '2027-03-16'))->toThrow(InvalidDeferral::class, 'nothing is left')
        ->and(AuditEvent::query()->where('event', 'deferral.finished')->count())->toBe(1);
});

it('ends a foreign one at the value that is left', function () {
    $licence = $this->deferrals->create('Licence', DeferralKind::PrepaidExpense, 'rent_expense', usd('100'), '2027-01-01', '2027-03-31', rate: '48.335');
    $this->deferrals->run('2027-01-31');
    $this->deferrals->finish($licence, '2027-02-10');

    expect(($this->baseOf)('5210'))->toBe('4833.50')->and($this->books->balance('1401')->in('USD')->amount())->toBe('-100.00');
});

it('counts a part again when its entry was reversed', function () {
    $insurance = ($this->insurance)();
    [$january] = $this->deferrals->run('2027-02-28')->entries;
    $this->books->reverse($january);

    // Not by itself: somebody reversed it for a reason.
    expect($this->deferrals->run('2027-02-28')->entries)->toBe([])
        ->and($this->deferrals->outstanding($insurance)->amount())->toBe('1100.00');

    $this->deferrals->finish($insurance, '2027-03-15');
    expect(($this->baseOf)('5210'))->toBe('1200.00');
});

it('can be stopped and resumed', function () {
    $insurance = ($this->insurance)();
    $this->deferrals->stop($insurance);
    expect($this->deferrals->run('2027-03-31')->entries)->toBe([]);

    $this->deferrals->resume($insurance);
    expect($this->deferrals->run('2027-03-31')->entries)->toHaveCount(3);
});

it('does not post one that was stopped while the run was going', function () {
    $insurance = ($this->insurance)();
    JournalEntry::created(fn () => Deferral::query()->whereKey($insurance->id)->update(['is_stopped' => true]));

    expect($this->deferrals->run('2027-03-31')->entries)->toHaveCount(1);
});

it('posts the months that are left somewhere else', function () {
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'A', 'A');
    $this->books->dimensions()->addValue('cost_center', 'B', 'B');
    $insurance = ($this->insurance)(dimensions: ['cost_center' => 'A']);
    [$january] = $this->deferrals->run('2027-01-31')->entries;

    $this->deferrals->change($insurance, 'general_expense', ['cost_center' => ['A' => 1, 'B' => 3]]);
    [$february] = $this->deferrals->run('2027-02-28')->entries;
    $shares = fn (JournalEntry $entry) => $entry->lines()->with(['account', 'dimensions'])->orderBy('id')->get()
        ->map(fn ($line) => [$line->account->code, $line->dimensions->pluck('amount')->all()])->all();

    expect($shares($january))->toBe([['5210', [10000]], ['1401', []]])
        ->and($shares($february))->toBe([[$this->books->roles()->resolve('general_expense')->code, [2500, 7500]], ['1401', []]]);
});

it('refuses what cannot be spread', function (Closure $create, string $exception, string $message) {
    expect(fn () => $create->bindTo($this)())->toThrow($exception, $message)
        ->and(Deferral::query()->exists())->toBeFalse();
})->with([
    'no name' => [fn () => $this->deferrals->create(' ', DeferralKind::PrepaidExpense, 'rent_expense', egp('1'), '2027-01-01', '2027-01-31'), InvalidDeferral::class, '1 to 191'],
    'a long name' => [fn () => $this->deferrals->create(str_repeat('ع', 192), DeferralKind::PrepaidExpense, 'rent_expense', egp('1'), '2027-01-01', '2027-01-31'), InvalidDeferral::class, '1 to 191'],
    'nothing' => [fn () => ($this->insurance)('0'), InvalidDeferral::class, 'above zero'],
    'less than nothing' => [fn () => ($this->insurance)('-1'), InvalidDeferral::class, 'above zero'],
    'an end before the start' => [fn () => ($this->insurance)('1', '2026-12-31'), InvalidDeferral::class, 'ends before it starts'],
    'no whole months' => [fn () => ($this->insurance)('1', '2027-02-27'), InvalidDeferral::class, 'whole months'],
    'more than 50 years' => [fn () => ($this->insurance)('1', '2077-01-31'), InvalidDeferral::class, 'more than 600 months'],
    'a group' => [fn () => $this->deferrals->create('X', DeferralKind::PrepaidExpense, $this->books->account('1100'), egp('1'), '2027-01-01', '2027-01-31'), InvalidDeferral::class, 'a group or a control account'],
    'a control account' => [fn () => ($this->insurance)('1', holding: 'accounts_receivable'), InvalidDeferral::class, 'a group or a control account'],
    'a role without an account' => [fn () => $this->deferrals->create('X', DeferralKind::PrepaidExpense, 'nowhere', egp('1'), '2027-01-01', '2027-01-31'), AccountRoleNotMapped::class, 'nowhere'],
    'an account of another entity' => [fn () => $this->deferrals->create('X', DeferralKind::PrepaidExpense, Books::open('OTHER')->account('5210'), egp('1'), '2027-01-01', '2027-01-31'), EntityMismatch::class, 'ACME'],
    'an unknown value' => [fn () => ($this->insurance)('1', dimensions: ['cost_center' => 'X']), DimensionNotFound::class, 'cost_center'],
    'no rate' => [fn () => $this->deferrals->create('X', DeferralKind::PrepaidExpense, 'rent_expense', usd('1'), '2027-01-01', '2027-01-31'), ExchangeRateNotFound::class, 'USD'],
    'a rate and a base amount' => [fn () => $this->deferrals->create('X', DeferralKind::PrepaidExpense, 'rent_expense', usd('1'), '2027-01-01', '2027-01-31', rate: '50', base: egp('50')), InvalidDeferral::class, 'not both'],
    'a rate for an accrual' => [fn () => $this->deferrals->create('X', DeferralKind::AccruedExpense, 'rent_expense', usd('1'), '2027-01-01', '2027-01-31', rate: '50'), InvalidDeferral::class, 'rate of every day'],
    'a rate for the base currency' => [fn () => ($this->insurance)('1', rate: '1'), InvalidDeferral::class, 'needs no rate'],
    'a base amount in another currency' => [fn () => $this->deferrals->create('X', DeferralKind::PrepaidExpense, 'rent_expense', usd('1'), '2027-01-01', '2027-01-31', base: usd('50')), InvalidDeferral::class, 'in EGP'],
    'a base amount of nothing' => [fn () => $this->deferrals->create('X', DeferralKind::PrepaidExpense, 'rent_expense', usd('1'), '2027-01-01', '2027-01-31', base: egp('0')), InvalidDeferral::class, 'above zero'],
]);

it('accepts exactly 50 years', function () {
    expect(($this->insurance)('600', '2076-12-31')->parts()->count())->toBe(600);
});

it('has a name of its own in every entity', function () {
    $insurance = ($this->insurance)();
    $other = Books::open('OTHER');
    $other->deferrals()->create('Insurance', DeferralKind::PrepaidExpense, 'rent_expense', egp('1'), '2027-01-01', '2027-01-31');

    expect(fn () => ($this->insurance)())->toThrow(InvalidDeferral::class, 'already is')
        ->and($this->deferrals->query()->sole()->is($insurance))->toBeTrue()
        ->and(fn () => $other->deferrals()->stop($insurance))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->deferrals()->outstanding($insurance))->toThrow(EntityMismatch::class)
        ->and($other->deferrals()->run('2027-01-31')->entries)->toHaveCount(1);
});

it('keeps the accounts it needs', function () {
    $garden = $this->books->accounts()->create('5298', 'Garden', AccountType::Expense, '5200');
    $holding = $this->books->accounts()->create('1498', 'Garden, prepaid', AccountType::Asset, '1400');
    $this->deferrals->create('Garden', DeferralKind::PrepaidExpense, $garden, egp('1'), '2027-01-01', '2027-01-31', holding: $holding);

    expect(fn () => $this->books->accounts()->delete($garden))->toThrow(AccountInUse::class)
        ->and(fn () => $this->books->accounts()->delete($holding))->toThrow(AccountInUse::class);
});

it('stops when the feature is off, and lets a deferral be stopped', function () {
    $insurance = ($this->insurance)();
    $this->books->features()->disable('deferrals');

    expect(fn () => $this->deferrals->create('B', DeferralKind::PrepaidExpense, 'rent_expense', egp('1'), '2027-01-01', '2027-01-31'))->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->deferrals->run())->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->deferrals->finish($insurance, '2027-01-31'))->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->deferrals->change($insurance, 'rent_expense'))->toThrow(FeatureDisabled::class)
        ->and($this->deferrals->stop($insurance)->is_stopped)->toBeTrue();

    $this->artisan('accounting:recurring', ['--until' => '2027-01-31'])->expectsOutputToContain('[ACME] does not use deferrals.')->assertSuccessful();
});

it('needs dimensions for a cost center', function () {
    $this->books->features()->disable('dimensions');

    expect(fn () => ($this->insurance)('1', dimensions: ['cost_center' => 'A']))->toThrow(FeatureDisabled::class);
});

it('runs from the scheduler', function () {
    ($this->insurance)();
    $this->deferrals->create('Interest', DeferralKind::AccruedExpense, 'rent_expense', usd('20'), '2027-01-01', '2027-02-28');

    $this->artisan('accounting:recurring', ['--until' => '2027-02-28'])
        ->expectsOutputToContain('[ACME] posted 2 deferrals.')
        ->expectsOutputToContain('Interest, 2027-01-31: No spot rate from USD to EGP')
        ->assertFailed();
});
