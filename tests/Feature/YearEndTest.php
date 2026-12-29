<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MohamedMoussaSoli\Accounting\Closing\Events\FiscalYearClosed;
use MohamedMoussaSoli\Accounting\Closing\Events\FiscalYearReopened;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidFiscalYear;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPeriodTransition;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidYearEnd;
use MohamedMoussaSoli\Accounting\Exceptions\OutdatedRecord;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodHasDrafts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->year = FiscalYear::query()->sole();
    $this->yearEnd = $this->books->yearEnd();
    $this->post = fn (string $on, string $debit, string $credit, string $amount) => $this->books->journal()->on($on)->debit($debit, egp($amount))->credit($credit, egp($amount))->post();
    $this->base = fn (string $code, ?string $on = null) => $this->books->balance($code, $on)->base->amount();
});

afterEach(fn () => expect($this->books->verifier()->problems())->toBe([]));

/** @return list<string> */
function closingLines(FiscalYear $year): array
{
    return $year->closingEntry()->lines()->with(['account', 'entry'])->get()
        ->map(fn (JournalLine $line) => "{$line->account->code} {$line->side()->value} {$line->money()} {$line->baseMoney()}")->all();
}

it('closes a whole year and carries on in the next', function () {
    $ali = Customer::query()->create(['name' => 'Ali']);
    $next = $this->books->periods()->createYear('2028-01-01');
    ($this->post)('2027-01-01', 'main_cash', 'capital', '100000');
    $invoice = $this->books->documents()->invoice($ali, 'USD')->rate('48')->on('2027-11-10')->line('Goods', '1000')->issue();
    $this->books->recurring()->create('Rent', $this->books->journal()->on('2027-01-31')->debit('rent_expense', egp('1000'))->credit('main_cash', egp('1000')), times: 24);
    expect($this->books->recurring()->run('2027-12-31')->entries)->toHaveCount(12);
    $this->books->revaluation()->post('2027-12-31', ['USD' => '50']);
    $this->books->journal()->on('2027-12-31')->adjusting()->debit('depreciation_expense', egp('3000'))->credit('accumulated_depreciation', egp('3000'))->post();
    $before = $this->books->balanceSheet('2027-12-31');
    $income = $this->books->incomeStatement('2027-01-01', '2027-12-31')->toArray();

    $year = $this->yearEnd->close($this->year);
    $sheet = $this->books->balanceSheet('2027-12-31');

    // 48,000 sales + 2,000 exchange gain - 12,000 rent - 3,000 depreciation.
    expect($income['net_profit'])->toBe('35000.00')
        ->and($year->isClosed())->toBeTrue()
        ->and($year->periods->pluck('status')->unique()->all())->toBe([PeriodStatus::Closed])
        ->and($this->books->incomeStatement('2027-01-01', '2027-12-31')->toArray())->toBe($income)
        ->and(($this->base)('3201'))->toBe('35000.00')
        ->and([$sheet->priorEarnings->amount(), $sheet->currentEarnings->amount()])->toBe(['0.00', '0.00'])
        ->and($sheet->totalEquity()->equals($before->totalEquity()))->toBeTrue()
        ->and($sheet->isBalanced())->toBeTrue()
        ->and(fn () => ($this->post)('2027-12-31', 'main_cash', 'capital', '1'))->toThrow(PeriodClosed::class);

    // The new year starts with nothing but the reversed exchange gain.
    expect($this->books->incomeStatement('2028-01-01', '2028-01-01')->netProfit->amount())->toBe('-2000.00')
        ->and(($this->base)('1201', '2028-01-01'))->toBe('48000.00');

    $this->books->payments()->receive($ali, usd('1000'))->on('2028-01-20')->through('main_bank')->rate('51')->against($invoice)->post();
    $this->books->recurring()->run('2028-01-31');
    expect($this->books->incomeStatement('2028-01-01', '2028-12-31')->netProfit->amount())->toBe('0.00')
        ->and($this->books->balanceSheet('2028-01-31')->isBalanced())->toBeTrue();

    $this->yearEnd->close($next);
    expect(($this->base)('3201'))->toBe('35000.00')
        ->and(($this->base)('4302'))->toBe('0.00')
        ->and($this->books->incomeStatement(null, '2028-12-31')->netProfit->amount())->toBe('35000.00');
});

it('posts one entry that empties every account in each of its currencies', function () {
    $this->books->journal()->on('2027-02-01')->debit('main_bank', usd('100'), rate: '48')->credit('sales_revenue', usd('100'), rate: '48')->post();
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    ($this->post)('2027-02-01', 'rent_expense', 'main_cash', '6000');
    $entry = $this->yearEnd->close($this->year)->closingEntry();

    expect(closingLines($this->year))->toBe(['4101 debit 500.00 EGP 500.00 EGP', '4101 debit 100.00 USD 4800.00 EGP', '5210 credit 6000.00 EGP 6000.00 EGP', '3201 debit 700.00 EGP 700.00 EGP'])
        ->and($entry->only(['memo', 'type', 'is_adjusting']))->toBe(['memo' => 'Closing of 2027', 'type' => EntryType::Closing, 'is_adjusting' => true])
        ->and($entry->source->is($this->year))->toBeTrue()
        ->and($this->books->balance('4101')->in('USD')->isZero())->toBeTrue()
        ->and(($this->base)('3201'))->toBe('-700.00');
});

it('empties what different rates left behind', function (array $lines, array $expected) {
    foreach ($lines as [$debit, $credit, $amount, $rate]) {
        $this->books->journal()->on('2027-02-01')->debit($debit, usd($amount), rate: $rate)->credit($credit, usd($amount), rate: $rate)->post();
    }

    $this->yearEnd->close($this->year);

    expect(closingLines($this->year))->toBe($expected)
        ->and($this->books->balance('4101')->in('USD')->isZero())->toBeTrue()
        ->and($this->books->balance('4101')->base->isZero())->toBeTrue();
})->with([
    'dollars without a value' => [[['main_bank', 'sales_revenue', '100', '45'], ['sales_revenue', 'main_bank', '90', '50']], ['4101 debit 10.00 USD 0.00 EGP']],
    'a value without dollars' => [[['main_bank', 'sales_revenue', '100', '48'], ['sales_revenue', 'main_bank', '100', '50']], ['4101 credit 0.00 USD 200.00 EGP', '3201 debit 200.00 EGP 200.00 EGP']],
    'dollars on one side and their value on the other' => [
        [['main_bank', 'sales_revenue', '100', '45'], ['sales_revenue', 'main_bank', '95', '50']],
        ['4101 debit 5.00 USD 0.00 EGP', '4101 credit 0.00 USD 250.00 EGP', '3201 debit 250.00 EGP 250.00 EGP'],
    ],
    'more dollars out than in' => [[['sales_revenue', 'main_bank', '10', '50']], ['4101 credit 10.00 USD 500.00 EGP', '3201 debit 500.00 EGP 500.00 EGP']],
    'nothing at all' => [[['main_bank', 'sales_revenue', '10', '50'], ['sales_revenue', 'main_bank', '10', '50'], ['main_bank', 'service_revenue', '1', '1']], ['4102 debit 1.00 USD 1.00 EGP', '3201 credit 1.00 EGP 1.00 EGP']],
]);

it('closes a year in which profit and loss are even', function () {
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    ($this->post)('2027-02-01', 'rent_expense', 'main_cash', '500');
    $this->yearEnd->close($this->year);

    expect(closingLines($this->year))->toBe(['4101 debit 500.00 EGP 500.00 EGP', '5210 credit 500.00 EGP 500.00 EGP']);
});

it('closes a year without revenue and expenses without an entry, and reopens it', function () {
    ($this->post)('2027-02-01', 'main_cash', 'capital', '500');

    expect($this->yearEnd->close($this->year)->closingEntry())->toBeNull()
        ->and($this->yearEnd->reopen($this->year->fresh(), 'Forgot something')->isClosed())->toBeFalse()
        ->and(JournalEntry::query()->count())->toBe(1);
});

it('closes whatever periods are still open, and a closed adjusting period too', function () {
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    $periods = $this->year->periods;
    $this->books->periods()->close($periods[0]);
    $this->books->periods()->softClose($periods[1]);
    $this->books->periods()->close($periods[12]);

    expect($this->yearEnd->close($this->year)->periods()->where('status', '!=', 'closed')->exists())->toBeFalse()
        ->and(AuditEvent::query()->where('event', 'period.status_changed')->get()->pluck('payload.reason')->filter()->values()->all())->toBe(['Closing of 2027']);
});

it('closes accounts that need a cost center or were deactivated', function () {
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->require('4101', 'cost_center');
    $this->books->accounts()->update('4101', ['is_active' => false]);

    $this->yearEnd->close($this->year);

    expect(($this->base)('3201'))->toBe('500.00');
});

it('keeps the figures of every cost center', function () {
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'HQ', 'Head office');
    $this->books->journal()->on('2027-02-01')->debit('rent_expense', egp('70'), dimensions: ['cost_center' => 'HQ'])->credit('main_cash', egp('70'))->post();
    ($this->post)('2027-02-01', 'rent_expense', 'main_cash', '30');
    $summary = fn () => $this->books->reports()->dimensionSummary('cost_center', '2027-01-01', '2027-12-31')->toArray();
    $before = $summary();
    $this->yearEnd->close($this->year);

    expect($summary())->toBe($before);
});

it('splits a revenue account that is kept by party', function () {
    [$ali, $mona] = [Customer::query()->create(['name' => 'Ali']), Customer::query()->create(['name' => 'Mona'])];
    $this->books->accounts()->create('4900', 'Rebates', AccountType::Revenue, parent: '4000', control: true);

    foreach ([[$ali, '10'], [$mona, '20']] as [$party, $amount]) {
        $this->books->journal()->on('2027-02-01')->allowControlAccounts()->debit('main_cash', egp($amount))->credit($this->books->account('4900'), egp($amount), $party)->post();
    }

    expect($this->yearEnd->close($this->year)->closingEntry()->lines()->whereNotNull('party_id')->pluck('base_debit', 'party_id')->all())->toBe([$ali->id => 1000, $mona->id => 2000]);
});

it('shows a trial balance with or without the closing entry', function () {
    $this->books->periods()->createYear('2028-01-01');
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    $this->yearEnd->close($this->year);
    ($this->post)('2028-02-01', 'main_cash', 'sales_revenue', '70');
    $closing = fn (string $from, string $to, ...$options) => collect($this->books->reports()->trialBalance($from, $to, ...$options)->rows)
        ->mapWithKeys(fn ($row) => [$row->account->code => $row->closing->amount()])->only(['3201', '4101'])->all();

    expect($closing('2027-01-01', '2027-12-31'))->toBe(['3201' => '-500.00', '4101' => '0.00'])
        ->and($closing('2027-01-01', '2027-12-31', includeClosing: false))->toBe(['4101' => '-500.00'])
        ->and($closing('2027-01-01', '2027-12-31', includeAdjusting: false, includeClosing: false))->toBe(['4101' => '-500.00'])
        ->and($closing('2028-01-01', '2028-12-31', includeClosing: false))->toBe(['3201' => '-500.00', '4101' => '-70.00']);
});

it('reopens a year, and closes it again with the correction in it', function () {
    Event::fake([FiscalYearClosed::class, FiscalYearReopened::class]);
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    $first = $this->yearEnd->close($this->year)->closingEntry();
    $year = $this->yearEnd->reopen($this->year->fresh(), 'Late bill');

    expect($year->isClosed())->toBeFalse()
        ->and($year->closingEntry())->toBeNull()
        ->and($first->reversal->only(['memo', 'is_adjusting']))->toBe(['memo' => 'Reopening of 2027', 'is_adjusting' => true])
        ->and($first->reversal->entry_date->format('Y-m-d'))->toBe('2027-12-31')
        ->and($year->periods->where('status', PeriodStatus::Open)->pluck('number')->all())->toBe([13])
        ->and($this->books->incomeStatement('2027-01-01', '2027-12-31')->netProfit->amount())->toBe('500.00')
        ->and(($this->base)('3201'))->toBe('0.00');

    $this->books->periods()->reopen($this->books->periods()->on('2027-03-01'), 'Late bill');
    ($this->post)('2027-03-01', 'rent_expense', 'main_cash', '100');
    $this->yearEnd->close($year);

    expect(($this->base)('3201'))->toBe('400.00')
        ->and($this->books->incomeStatement('2027-01-01', '2027-12-31')->netProfit->amount())->toBe('400.00')
        ->and(AuditEvent::query()->where('event', 'like', 'fiscal_year.%')->orderBy('id')->get()->map(fn ($event) => [$event->event, $event->payload])->all())->toEqual([
            ['fiscal_year.created', ['name' => '2027']],
            ['fiscal_year.closed', ['name' => '2027', 'profit' => '500.00 EGP']],
            ['fiscal_year.reopened', ['name' => '2027', 'reason' => 'Late bill']],
            ['fiscal_year.closed', ['name' => '2027', 'profit' => '400.00 EGP']],
        ]);
    Event::assertDispatched(FiscalYearClosed::class, fn ($event) => $event->year->is($year) && $event->profit->amount() === '400.00');
    Event::assertDispatched(FiscalYearReopened::class, fn ($event) => $event->reason === 'Late bill');
});

it('closes years in order and reopens them backwards', function () {
    $next = $this->books->periods()->createYear('2028-01-01');
    expect(fn () => $this->yearEnd->close($next))->toThrow(InvalidYearEnd::class, 'Close fiscal year [2027] before [2028].');

    $year = $this->yearEnd->close($this->year);
    $next = $this->yearEnd->close($next);
    expect(fn () => $this->yearEnd->reopen($year, 'x'))->toThrow(InvalidYearEnd::class, 'Reopen fiscal year [2028] before [2027].')
        ->and(fn () => $this->yearEnd->close($year))->toThrow(InvalidYearEnd::class, 'already closed');

    $this->yearEnd->reopen($next, 'x');
    expect($this->yearEnd->reopen($year, 'x')->isClosed())->toBeFalse()
        ->and(fn () => $this->yearEnd->reopen($this->year->fresh(), 'x'))->toThrow(InvalidYearEnd::class, 'is not closed');
});

it('protects a closed year from every side', function () {
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    $this->books->periods()->createYear('2028-01-01');
    $year = $this->yearEnd->close($this->year);

    expect(fn () => $this->books->reverse($year->closingEntry(), '2028-01-01'))->toThrow(InvalidReversal::class, 'Reopen the year instead')
        ->and(fn () => $this->books->periods()->reopen($year->periods[0], 'x'))->toThrow(InvalidPeriodTransition::class, 'Reopen the year first')
        ->and(fn () => $this->books->periods()->createYear('2026-01-01'))->toThrow(InvalidFiscalYear::class, 'it is closed')
        ->and($this->books->periods()->createYear('2029-01-01')->name)->toBe('2029');
});

it('changes nothing when it cannot finish', function (Closure $spoil, string $exception, string $message) {
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    $spoil->bindTo($this)();

    expect(fn () => $this->yearEnd->close($this->year))->toThrow($exception, $message)
        ->and($this->year->fresh()->isClosed())->toBeFalse()
        ->and($this->year->periods()->where('status', 'closed')->exists())->toBeFalse()
        ->and(JournalEntry::query()->where('type', 'closing')->exists())->toBeFalse();
})->with([
    'a draft in a month' => [fn () => $this->books->journal()->on('2027-05-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft(), PeriodHasDrafts::class, '2027/5'],
    'a draft adjustment' => [fn () => $this->books->journal()->on('2027-12-31')->adjusting()->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft(), PeriodHasDrafts::class, '2027/13'],
    'a month that never opened' => [fn () => setPeriodStatus($this->books->periods()->on('2027-06-01'), 'future'), InvalidYearEnd::class, 'Period [2027/6] has not been opened yet.'],
    'profit that would go nowhere' => [fn () => $this->books->roles()->assign('retained_earnings', '4201'), InvalidYearEnd::class, 'leads to [4201]'],
]);

it('needs a reason to reopen', function () {
    $year = $this->yearEnd->close($this->year);

    expect(fn () => $this->yearEnd->reopen($year, ' '))->toThrow(InvalidPeriodTransition::class)->and($year->fresh()->isClosed())->toBeTrue();
});

it('only touches years of its own entity', function () {
    Books::open('OTHER')->yearEnd()->close($this->year);
})->throws(EntityMismatch::class);

it('refuses to add up a ledger it cannot see completely', function () {
    ($this->post)('2027-02-01', 'main_cash', 'sales_revenue', '500');
    $hidden = DB::table('acc_number_sequences')->where('key', 'posted');
    $hidden->increment('value');

    expect(fn () => $this->yearEnd->close($this->year))->toThrow(OutdatedRecord::class);
    $hidden->decrement('value');
});
