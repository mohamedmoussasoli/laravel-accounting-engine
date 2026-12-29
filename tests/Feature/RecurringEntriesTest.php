<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Closing\Frequency;
use MohamedMoussaSoli\Accounting\Closing\Models\RecurringEntry;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidRecurringEntry;
use MohamedMoussaSoli\Accounting\Exceptions\JournalNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->recurring = $this->books->recurring();
    $this->rent = fn (string $on = '2027-01-31', string $amount = '100'): JournalBuilder => $this->books->journal()->on($on)->debit('rent_expense', egp($amount))->credit('main_cash', egp($amount));
});

afterEach(fn () => expect($this->books->verifier()->problems())->toBe([]));

/** @return list<string> */
function daysOf(iterable $entries): array
{
    return collect($entries)->map(fn (JournalEntry $entry) => $entry->entry_date->format('Y-m-d'))->all();
}

it('posts every day that is due, once', function () {
    $rent = $this->recurring->create('Rent', ($this->rent)()->memo('Office rent'));
    $run = $this->recurring->run('2027-04-15');

    // The 31st comes back after a shorter month.
    expect(daysOf($run->entries))->toBe(['2027-01-31', '2027-02-28', '2027-03-31'])
        ->and($run->failures)->toBe([])
        ->and($run->entries[0]->memo)->toBe('Office rent')
        ->and($run->entries[0]->source->is($rent))->toBeTrue()
        ->and($this->recurring->run('2027-04-15')->entries)->toBe([])
        ->and(daysOf($this->recurring->run('2027-04-30')->entries))->toBe(['2027-04-30'])
        ->and($rent->fresh()->next_on->format('Y-m-d'))->toBe('2027-05-31')
        ->and($rent->entries()->count())->toBe(4)
        ->and($this->books->balance('5210')->base->amount())->toBe('400.00');
});

it('knows the days of every frequency', function (string $start, Frequency $frequency, int $every, array $days) {
    foreach (['2025-01-01', '2026-01-01', '2028-01-01', '2029-01-01'] as $year) {
        $this->books->periods()->createYear($year);
    }

    $this->recurring->create('Rent', ($this->rent)($start), $frequency, $every, times: count($days));

    expect(daysOf($this->recurring->run('2029-12-31')->entries))->toBe($days);
})->with([
    'daily' => ['2027-01-30', Frequency::Daily, 1, ['2027-01-30', '2027-01-31', '2027-02-01']],
    'every two weeks' => ['2027-01-20', Frequency::Weekly, 2, ['2027-01-20', '2027-02-03', '2027-02-17']],
    'quarterly' => ['2027-01-31', Frequency::Monthly, 3, ['2027-01-31', '2027-04-30', '2027-07-31']],
    'yearly' => ['2027-03-01', Frequency::Yearly, 1, ['2027-03-01', '2028-03-01']],
    'a leap day' => ['2028-02-29', Frequency::Yearly, 1, ['2028-02-29', '2029-02-28']],
]);

it('stops after its last day', function (array $end) {
    $rent = $this->recurring->create('Rent', ($this->rent)(), ...$end);

    expect(daysOf($this->recurring->run('2027-12-31')->entries))->toBe(['2027-01-31', '2027-02-28'])
        ->and($rent->fresh()->next_on)->toBeNull()
        ->and(fn () => $this->recurring->skip($rent))->toThrow(InvalidRecurringEntry::class, 'is finished')
        ->and($this->recurring->resume($rent, '2030-01-01')->next_on)->toBeNull();
})->with(['on a day of its own' => [['until' => '2027-02-28']], 'between two days' => [['until' => '2027-03-30']], 'after so many times' => [['times' => 2]]]);

it('runs until today by default', function () {
    $this->recurring->create('Rent', ($this->rent)('2027-01-10'));
    $this->travelTo('2027-02-10 09:00');

    expect(daysOf($this->recurring->run()->entries))->toBe(['2027-01-10', '2027-02-10']);
});

it('keeps everything about the entry', function () {
    $ali = Customer::query()->create(['name' => 'Ali']);
    $this->books->journals()->create('SAL', 'Sales');
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'A', 'A');
    $this->books->dimensions()->addValue('cost_center', 'B', 'B');
    $this->books->roles()->override('sales_revenue', '4102', ['kind' => 'service']);
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-10', 'contract');
    $this->books->rates()->set('USD', 'EGP', '51', '2027-02-10', 'contract');

    $this->recurring->create('Retainer', $this->books->journal('SAL')->on('2027-01-10')->rateType('contract')->allowControlAccounts()
        ->debit($this->books->account('1201'), usd('10'), $ali, dueOn: '2027-01-25', reference: 'C-1', description: 'Support')
        ->credit('sales_revenue', usd('10'), dimensions: ['cost_center' => ['A' => 60, 'B' => 40]], context: ['kind' => 'service']));
    [, $entry] = $this->recurring->run('2027-02-28')->entries;
    [$debit, $credit] = $entry->lines()->with(['account', 'dimensions'])->get()->all();

    expect($entry->journal->code)->toBe('SAL')
        ->and($entry->memo)->toBe('Retainer')
        ->and($debit->only(['base_debit', 'party_id', 'reference', 'description']))->toBe(['base_debit' => 51000, 'party_id' => (string) $ali->id, 'reference' => 'C-1', 'description' => 'Support'])
        ->and($debit->due_on->format('Y-m-d'))->toBe('2027-02-25')
        ->and($credit->account->code)->toBe('4102')
        ->and($credit->dimensions->pluck('base_amount')->all())->toBe([30600, 20400]);
});

it('can leave the posting to a person', function () {
    $this->recurring->create('Rent', ($this->rent)(), asDraft: true);
    [$draft] = $this->recurring->run('2027-01-31')->entries;

    expect($draft->status)->toBe(EntryStatus::Draft)
        ->and($this->recurring->run('2027-01-31')->entries)->toBe([])
        ->and($this->books->ledger()->postDraft($draft)->isPosted())->toBeTrue();
});

it('waits with what fails, and goes on with the rest', function () {
    $dollars = $this->recurring->create('Hosting', $this->books->journal()->on('2027-01-10')->debit('general_expense', usd('10'))->credit('main_bank', usd('10')));
    $this->recurring->create('Rent', ($this->rent)());
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-10');
    $run = $this->recurring->run('2027-02-28');
    [$failure] = $run->failures;

    expect(daysOf($run->entries))->toBe(['2027-01-10', '2027-01-31', '2027-02-28'])
        ->and($run->failures)->toHaveCount(1)
        ->and($failure->reason)->toBeInstanceOf(ExchangeRateNotFound::class)
        ->and($failure->source->is($dollars))->toBeTrue()
        ->and($failure->day->format('Y-m-d'))->toBe('2027-02-10');

    $this->books->rates()->set('USD', 'EGP', '51', '2027-02-10');
    expect(daysOf($this->recurring->run('2027-02-28')->entries))->toBe(['2027-02-10']);
});

it('skips a day that can no longer be posted', function () {
    $rent = $this->recurring->create('Rent', ($this->rent)());
    $this->books->periods()->close($this->books->periods()->on('2027-01-31'));
    expect($this->recurring->run('2027-02-28')->failures[0]->reason)->toBeInstanceOf(PeriodClosed::class);

    $this->recurring->skip($rent);
    expect(daysOf($this->recurring->run('2027-02-28')->entries))->toBe(['2027-02-28']);
});

it('pauses, and resumes from a day on', function () {
    $rent = $this->recurring->create('Rent', ($this->rent)());
    $this->recurring->pause($rent);
    expect($this->recurring->run('2027-05-01')->entries)->toBe([]);

    $this->recurring->resume($rent, '2027-03-31');
    expect(daysOf($this->recurring->run('2027-05-01')->entries))->toBe(['2027-03-31', '2027-04-30'])
        ->and(AuditEvent::query()->where('event', 'like', 'recurring_entry.%')->orderBy('id')->pluck('event')->all())->toBe(['recurring_entry.created', 'recurring_entry.paused', 'recurring_entry.resumed']);
});

it('does not post what was paused after the run had started', function () {
    $this->recurring->create('First', ($this->rent)('2027-01-10'));
    $second = $this->recurring->create('Second', ($this->rent)('2027-01-20'));
    JournalEntry::created(fn () => DB::table('acc_recurring_entries')->where('id', $second->id)->update(['is_paused' => true]));

    expect(daysOf($this->recurring->run('2027-01-31')->entries))->toBe(['2027-01-10']);
});

it('changes what comes next, not what was', function () {
    $rent = $this->recurring->create('Rent', ($this->rent)());
    $this->recurring->run('2027-01-31');
    $this->recurring->change($rent, ($this->rent)('2030-01-01', '120'));

    [$entry] = $this->recurring->run('2027-02-28')->entries;
    expect($entry->total)->toBe(12000)->and(daysOf([$entry]))->toBe(['2027-02-28']);
});

it('says so when an account is gone', function () {
    $this->books->accounts()->create('5299', 'Garden', AccountType::Expense, parent: '5200');
    $garden = $this->recurring->create('Garden', $this->books->journal()->on('2027-01-31')->debit($this->books->account('5299'), egp('5'))->credit('main_cash', egp('5')));
    $this->books->accounts()->delete('5299');

    expect($this->recurring->run('2027-01-31')->failures[0]->reason)->toBeInstanceOf(AccountNotFound::class)
        ->and($garden->fresh()->next_on->format('Y-m-d'))->toBe('2027-01-31');
});

it('refuses an entry that could not come back', function (Closure $entry, string $message) {
    expect(fn () => $this->recurring->create('Rent', $entry->bindTo($this)()))->toThrow(InvalidRecurringEntry::class, $message)
        ->and(RecurringEntry::query()->exists())->toBeFalse();
})->with([
    'one line' => [fn () => $this->books->journal()->on('2027-01-31')->debit('main_cash', egp('1')), 'at least two lines'],
    'opening balances' => [fn () => ($this->rent)()->opening(), 'entered once'],
    'a balancing account' => [fn () => ($this->rent)()->balanceWith('capital'), 'entered once'],
    'a key' => [fn () => ($this->rent)()->idempotencyKey('k'), 'of its own'],
    'a source' => [fn () => ($this->rent)()->source($this->books->entity), 'of its own'],
    'an adjustment' => [fn () => ($this->rent)()->adjusting(), 'ordinary periods'],
    'a soft closed period' => [fn () => ($this->rent)()->allowSoftClosed(), 'ordinary periods'],
    'a fixed rate' => [fn () => $this->books->journal()->on('2027-01-31')->debit('main_bank', usd('1'), rate: ExchangeRate::of('USD', 'EGP', '50', '2027-01-31'))->credit('capital', usd('1')), 'its own rate'],
    'a fixed value' => [fn () => $this->books->journal()->on('2027-01-31')->debit('main_bank', usd('1'), base: egp('50'))->credit('capital', usd('1')), 'its own rate'],
    'nothing' => [fn () => $this->books->journal()->on('2027-01-31')->debit('main_bank', usd('0'))->credit('capital', usd('0')), 'above zero'],
    'no balance' => [fn () => $this->books->journal()->on('2027-01-31')->debit('main_bank', egp('2'))->credit('capital', egp('1')), 'balance in every currency'],
    'two currencies' => [fn () => $this->books->journal()->on('2027-01-31')->debit('main_bank', usd('1'))->credit('capital', egp('50')), 'balance in every currency'],
    'a group account' => [fn () => $this->books->journal()->on('2027-01-31')->debit($this->books->account('5200'), egp('1'))->credit('capital', egp('1')), '[5200] is a group account'],
    'an unsaved party' => [fn () => $this->books->journal()->on('2027-01-31')->debit('accounts_receivable', egp('1'), new Customer)->credit('capital', egp('1')), 'save its party first'],
]);

it('refuses a schedule that makes no sense', function (string $name, array $options, string $message) {
    expect(fn () => $this->recurring->create($name, ($this->rent)(), ...$options))->toThrow(InvalidRecurringEntry::class, $message);
})->with([
    'no name' => [' ', [], '1 to 191 characters'],
    'a long name' => [str_repeat('x', 192), [], '1 to 191 characters'],
    'every zero months' => ['Rent', ['every' => 0], '1 to 1000 steps'],
    'every 1001 months' => ['Rent', ['every' => 1001], '1 to 1000 steps'],
    'two ends' => ['Rent', ['until' => '2027-12-31', 'times' => 3], 'not both'],
    'never' => ['Rent', ['times' => 0], '1 to 10000 times'],
    'too often' => ['Rent', ['times' => 10001], '1 to 10000 times'],
    'an end before the start' => ['Rent', ['until' => '2027-01-30'], 'ends before it starts'],
]);

it('checks what the entry points to when it is saved', function (Closure $entry, string $exception) {
    expect(fn () => $this->recurring->create('Rent', $entry->bindTo($this)()))->toThrow($exception);
})->with([
    'a role without an account' => [fn () => $this->books->journal()->on('2027-01-31')->debit('nowhere', egp('1'))->credit('capital', egp('1')), AccountRoleNotMapped::class],
    'an account of another entity' => [fn () => $this->books->journal()->on('2027-01-31')->debit(Books::open('OTHER')->account('1101'), egp('1'))->credit('capital', egp('1')), EntityMismatch::class],
    'a journal that is not there' => [fn () => $this->books->journal('XXX')->on('2027-01-31')->debit('main_cash', egp('1'))->credit('capital', egp('1')), JournalNotFound::class],
    'a dimension that is not there' => [fn () => $this->books->journal()->on('2027-01-31')->debit('main_cash', egp('1'), dimensions: ['branch' => 'A'])->credit('capital', egp('1')), DimensionNotFound::class],
    'dimensions that are off' => [function () {
        $this->books->features()->disable('dimensions');

        return $this->books->journal()->on('2027-01-31')->debit('main_cash', egp('1'), dimensions: ['branch' => 'A'])->credit('capital', egp('1'));
    }, FeatureDisabled::class],
]);

it('has its own names in every entity', function () {
    $other = Books::open('OTHER');
    $rent = $this->recurring->create('Rent', ($this->rent)());
    $other->recurring()->create('Rent', $other->journal()->on('2027-01-31')->debit('rent_expense', egp('1'))->credit('main_cash', egp('1')));

    expect(fn () => $this->recurring->create('Rent', ($this->rent)()))->toThrow(InvalidRecurringEntry::class, 'already is')
        ->and(fn () => $other->recurring()->pause($rent))->toThrow(EntityMismatch::class)
        ->and($this->recurring->run('2027-01-31')->entries)->toHaveCount(1)
        ->and($this->recurring->query()->sole()->is($rent))->toBeTrue();
});

it('can be switched off', function () {
    $rent = $this->recurring->create('Rent', ($this->rent)());
    $this->books->features()->disable('recurring');

    expect(fn () => $this->recurring->run())->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->recurring->create('B', ($this->rent)()))->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->recurring->change($rent, ($this->rent)()))->toThrow(FeatureDisabled::class);
    $this->artisan('accounting:recurring', ['--until' => '2027-01-31'])->expectsOutputToContain('[ACME] does not use recurring entries.')->assertSuccessful();
    expect(JournalEntry::query()->exists())->toBeFalse();
});

it('runs from the scheduler for one entity or all', function () {
    $other = Books::open('OTHER');
    $this->recurring->create('Rent', ($this->rent)());
    $other->recurring()->create('Hosting', $other->journal()->on('2027-01-10')->debit('general_expense', usd('10'))->credit('main_bank', usd('10')));

    $this->artisan('accounting:recurring', ['entity' => 'ACME', '--until' => '2027-01-31'])->expectsOutputToContain('[ACME] posted 1 recurring entries.')->assertSuccessful();
    $this->artisan('accounting:recurring', ['--until' => '2027-01-31'])
        ->expectsOutputToContain('[ACME] posted 0 recurring entries.')
        ->expectsOutputToContain('Hosting, 2027-01-10: No spot rate from USD to EGP')
        ->assertFailed();
});
