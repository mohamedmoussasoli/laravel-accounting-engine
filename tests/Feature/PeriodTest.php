<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FiscalYearOverlap;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidFiscalYear;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPeriodTransition;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodHasDrafts;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodNotFound;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodFrequency;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;
use MohamedMoussaSoli\Accounting\Ledger\Events\PeriodStatusChanged;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Accounting::createEntity('ACME', 'Acme', 'EGP');
    $this->periods = $this->books->periods();
});

function ranges(iterable $periods): array
{
    return collect($periods)->map(fn (Period $period) => $period->starts_on->format('Y-m-d').'..'.$period->ends_on->format('Y-m-d'))->all();
}

it('creates twelve months and an adjusting period', function () {
    $year = $this->periods->createYear('2028-01-01');

    expect($year->name)->toBe('2028')
        ->and($year->ends_on->format('Y-m-d'))->toBe('2028-12-31')
        ->and($year->periods)->toHaveCount(13)
        ->and(ranges($year->periods)[1])->toBe('2028-02-01..2028-02-29')
        ->and(ranges($year->periods)[12])->toBe('2028-12-31..2028-12-31')
        ->and($year->periods->last()->is_adjusting)->toBeTrue()
        ->and($year->periods->where('is_adjusting', true))->toHaveCount(1)
        ->and($year->periods->first()->status)->toBe(PeriodStatus::Open);
});

it('supports a year that starts any day and quarterly periods', function () {
    $year = $this->periods->createYear('2027-07-15', 12, PeriodFrequency::Quarterly, status: PeriodStatus::Future);

    expect($year->name)->toBe('2027/2028')
        ->and(ranges($year->periods))->toBe([
            '2027-07-15..2027-10-14', '2027-10-15..2028-01-14', '2028-01-15..2028-04-14', '2028-04-15..2028-07-14', '2028-07-14..2028-07-14',
        ])
        ->and($year->periods->first()->status)->toBe(PeriodStatus::Future)
        ->and($year->periods->first()->label())->toBe('2027/2028/1');
});

it('allows one to eighteen months', function (int $months) {
    expect($this->periods->createYear('2027-01-01', $months)->periods)->toHaveCount($months + 1);
})->with([1, 18]);

it('refuses an impossible year', function (string $start, int $months, PeriodFrequency $frequency) {
    $this->periods->createYear($start, $months, $frequency);
})->with([
    'day 29' => ['2027-01-29', 12, PeriodFrequency::Monthly],
    'no months' => ['2027-01-01', 0, PeriodFrequency::Monthly],
    'too long' => ['2027-01-01', 19, PeriodFrequency::Monthly],
    'broken quarter' => ['2027-01-01', 10, PeriodFrequency::Quarterly],
])->throws(InvalidFiscalYear::class);

it('accepts a start on day 28', function () {
    expect($this->periods->createYear('2027-01-28', 1)->ends_on->format('Y-m-d'))->toBe('2027-02-27');
});

it('refuses years that overlap or share a name', function (string $start, ?string $name) {
    $this->periods->createYear('2027-01-01');

    expect(fn () => $this->periods->createYear($start, name: $name))->toThrow(FiscalYearOverlap::class);
})->with([
    'same start' => ['2027-01-01', 'other'],
    'starts on the last day' => ['2027-12-28', null],
    'ends on the first day' => ['2026-01-02', null],
    'same name' => ['2030-01-01', '2027'],
]);

it('accepts the years right before and after', function () {
    $this->periods->createYear('2027-01-01');
    $this->periods->createYear('2028-01-01');
    $this->periods->createYear('2026-01-01');

    expect($this->periods->on('2026-12-31')->number)->toBe(12)->and($this->periods->on('2028-01-01')->number)->toBe(1);
});

it('finds the period of a day', function () {
    $this->periods->createYear('2027-01-01');

    expect($this->periods->on('2027-02-28')->number)->toBe(2)
        ->and($this->periods->on('2027-03-01')->number)->toBe(3)
        ->and($this->periods->on('2027-12-31')->number)->toBe(12)
        ->and($this->periods->on('2027-12-31', adjusting: true)->number)->toBe(13)
        ->and(fn () => $this->periods->on('2028-01-01'))->toThrow(PeriodNotFound::class)
        ->and(fn () => $this->periods->on('2027-12-30', adjusting: true))->toThrow(PeriodNotFound::class, 'adjusting');
});

it('follows the allowed status changes', function (PeriodStatus $from, string $action, PeriodStatus|string $result) {
    $period = $this->periods->createYear('2027-01-01')->periods->first();
    setPeriodStatus($period, $from->value);

    $change = fn () => $action === 'reopen' ? $this->periods->reopen($period, 'audit') : $this->periods->{$action}($period);

    is_string($result)
        ? expect($change)->toThrow($result)
        : expect($change()->status)->toBe($result);
})->with([
    [PeriodStatus::Future, 'open', PeriodStatus::Open],
    [PeriodStatus::Future, 'softClose', InvalidPeriodTransition::class],
    [PeriodStatus::Future, 'close', InvalidPeriodTransition::class],
    [PeriodStatus::Future, 'reopen', InvalidPeriodTransition::class],
    [PeriodStatus::Open, 'open', InvalidPeriodTransition::class],
    [PeriodStatus::Open, 'softClose', PeriodStatus::SoftClosed],
    [PeriodStatus::Open, 'close', PeriodStatus::Closed],
    [PeriodStatus::Open, 'reopen', InvalidPeriodTransition::class],
    [PeriodStatus::SoftClosed, 'open', PeriodStatus::Open],
    [PeriodStatus::SoftClosed, 'softClose', InvalidPeriodTransition::class],
    [PeriodStatus::SoftClosed, 'close', PeriodStatus::Closed],
    [PeriodStatus::SoftClosed, 'reopen', InvalidPeriodTransition::class],
    [PeriodStatus::Closed, 'open', InvalidPeriodTransition::class],
    [PeriodStatus::Closed, 'softClose', InvalidPeriodTransition::class],
    [PeriodStatus::Closed, 'close', InvalidPeriodTransition::class],
    [PeriodStatus::Closed, 'reopen', PeriodStatus::Open],
]);

it('records and announces a status change', function () {
    Event::fake([PeriodStatusChanged::class]);
    $period = $this->periods->close($this->periods->createYear('2027-01-01')->periods->first());
    $this->periods->reopen($period, 'Late invoice');

    expect(AuditEvent::query()->where('event', 'period.status_changed')->orderByDesc('id')->first()->payload)
        ->toEqual(['from' => 'closed', 'to' => 'open', 'reason' => 'Late invoice']);
    Event::assertDispatched(fn (PeriodStatusChanged $event) => $event->from === PeriodStatus::Open && $event->period->status === PeriodStatus::Closed);
});

it('needs a reason to reopen', function () {
    $period = $this->periods->close($this->periods->createYear('2027-01-01')->periods->first());

    $this->periods->reopen($period, '  ');
})->throws(InvalidPeriodTransition::class, 'reason');

it('refuses the period of another entity', function () {
    $foreign = Books::open('OTHER')->periods()->on('2027-01-01');

    $this->periods->close($foreign);
})->throws(EntityMismatch::class);

it('does not close over drafts of the same period', function () {
    $books = Books::open('BOOKS');
    $draft = $books->journal()->on('2027-01-31')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft();
    $january = $books->periods()->on('2027-01-01');

    expect(fn () => $books->periods()->close($january))->toThrow(PeriodHasDrafts::class, '1 draft')
        ->and($books->periods()->close($books->periods()->on('2027-02-01'))->status)->toBe(PeriodStatus::Closed)
        ->and($books->periods()->softClose($january)->status)->toBe(PeriodStatus::SoftClosed);

    $books->ledger()->deleteDraft($draft);

    expect($books->periods()->close($january)->status)->toBe(PeriodStatus::Closed);
});

it('tells adjusting drafts from ordinary ones on the last day', function () {
    $books = Books::open('BOOKS');
    $books->journal()->on('2027-12-31')->adjusting()->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft();

    expect($books->periods()->close($books->periods()->on('2027-12-31'))->status)->toBe(PeriodStatus::Closed)
        ->and(fn () => $books->periods()->close($books->periods()->on('2027-12-31', adjusting: true)))->toThrow(PeriodHasDrafts::class);
});
