<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use MohamedMoussaSoli\Accounting\Approvals\Events\EntryRejected;
use MohamedMoussaSoli\Accounting\Approvals\Events\EntrySubmitted;
use MohamedMoussaSoli\Accounting\Approvals\Models\ApprovalRule;
use MohamedMoussaSoli\Accounting\Approvals\Models\Approver;
use MohamedMoussaSoli\Accounting\Closing\DeferralKind;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\ApprovalDenied;
use MohamedMoussaSoli\Accounting\Exceptions\ApprovalRequired;
use MohamedMoussaSoli\Accounting\Exceptions\ControlAccountProtected;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntryNotDraft;
use MohamedMoussaSoli\Accounting\Exceptions\EntryNotPending;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAllocation;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidApproval;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDeferral;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\JournalNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodHasDrafts;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

/*
 * Mona writes entries, Bassem approves up to 1000 and Dina anything.
 */
beforeEach(function () {
    $this->books = Books::open();
    $this->books->features()->enable('approvals');
    $this->approvals = $this->books->approvals();
    $this->approvals->allow('bassem', egp('1000'));
    $this->approvals->allow('dina');
    $this->entry = fn (string $amount = '100', string $on = '2027-01-15'): JournalBuilder => $this->books->journal()->on($on)->debit('rent_expense', egp($amount))->credit('main_cash', egp($amount));
    $this->submitted = function (string $amount = '100'): JournalEntry {
        signIn('mona');

        return $this->approvals->post(($this->entry)($amount));
    };
    signIn('mona');
});

afterEach(fn () => expect($this->books->verifier()->problems())->toBe([]));

function signIn(?string $id): void
{
    Auth::forgetGuards();

    if ($id !== null) {
        $user = new class extends User
        {
            protected $keyType = 'string';
        };
        test()->actingAs($user->forceFill(['id' => $id]));
    }
}

it('lets one person write an entry and another one post it', function () {
    Event::fake([EntrySubmitted::class]);
    $entry = ($this->submitted)();

    expect($entry->status)->toBe(EntryStatus::Pending)
        ->and($entry->submitted_by)->toBe('mona')
        ->and($entry->submitted_at)->not->toBeNull()
        ->and($entry->number)->toBeNull()
        ->and($this->books->balance('5210')->base->isZero())->toBeTrue()
        ->and($this->approvals->pending()->sole()->is($entry))->toBeTrue();
    Event::assertDispatched(EntrySubmitted::class, fn (EntrySubmitted $event) => $event->entry->is($entry));

    signIn('bassem');
    $posted = $this->approvals->approve($entry);

    expect($posted->fresh()->only(['status', 'number', 'created_by', 'submitted_by', 'approved_by', 'posted_by']))->toBe([
        'status' => EntryStatus::Posted, 'number' => 'GEN-2027-000001', 'created_by' => 'mona', 'submitted_by' => 'mona', 'approved_by' => 'bassem', 'posted_by' => 'bassem',
    ])
        ->and($this->books->balance('5210')->base->amount())->toBe('100.00')
        ->and($this->approvals->pending()->exists())->toBeFalse()
        ->and(AuditEvent::query()->whereIn('event', ['entry.submitted', 'entry.approved', 'entry.posted'])->orderBy('id')->pluck('event')->all())->toBe(['entry.submitted', 'entry.approved', 'entry.posted']);
});

it('cannot be avoided', function (Closure $post) {
    expect(fn () => $post->bindTo($this)())->toThrow(ApprovalRequired::class)
        ->and(JournalEntry::query()->where('status', EntryStatus::Posted)->exists())->toBeFalse();
})->with([
    'by posting directly' => [fn () => ($this->entry)()->post()],
    'by posting a draft' => [fn () => $this->books->ledger()->postDraft(($this->entry)()->saveDraft())],
    'by calling it an opening balance' => [fn () => $this->books->openingBalances('2027-01-01')->debit('main_cash', egp('5'))->credit('capital', egp('5'))->post()],
    'by an approver' => [function () {
        signIn('dina');
        ($this->entry)()->post();
    }],
    'by nobody' => [function () {
        signIn(null);
        ($this->entry)()->post();
    }],
]);

it('does not touch a pending entry', function () {
    $entry = ($this->submitted)();

    expect(fn () => $this->books->ledger()->postDraft($entry))->toThrow(EntryNotDraft::class)
        ->and(fn () => $this->books->ledger()->deleteDraft($entry))->toThrow(EntryNotDraft::class)
        ->and(fn () => $this->approvals->submit($entry))->toThrow(EntryNotDraft::class)
        ->and(fn () => $this->books->reverse($entry))->toThrow(InvalidReversal::class)
        ->and(fn () => $this->books->periods()->close($this->books->periods()->on('2027-01-15')))->toThrow(PeriodHasDrafts::class);
});

it('needs no approval up to a limit', function () {
    $this->approvals->requireAbove(egp('500'));

    expect($this->approvals->post(($this->entry)('500'))->isPosted())->toBeTrue()
        ->and($this->approvals->post(($this->entry)('500.01'))->status)->toBe(EntryStatus::Pending);

    $this->approvals->requireAbove(egp('600'));
    expect($this->approvals->post(($this->entry)('500.01'))->approved_by)->toBeNull()
        ->and(ApprovalRule::query()->count())->toBe(1)
        ->and(AuditEvent::query()->where('event', 'approval_rule.set')->count())->toBe(2);
});

it('can have another limit for one journal', function () {
    $this->books->journals()->create('PAY', 'Payroll');
    $this->approvals->requireAbove(egp('0'), 'PAY');
    $payroll = fn (): JournalBuilder => $this->books->journal('PAY')->on('2027-01-15')->debit('rent_expense', egp('1'))->credit('main_cash', egp('1'));

    // Without a general rule everything else still needs approval.
    expect($this->approvals->post(($this->entry)('1'))->isPosted())->toBeFalse();

    $this->approvals->requireAbove(egp('500'));
    expect($this->approvals->post(($this->entry)('1'))->isPosted())->toBeTrue()
        ->and($this->approvals->post($payroll())->isPosted())->toBeFalse();
});

it('compares foreign amounts in the base currency', function () {
    $this->approvals->requireAbove(egp('500'));
    $entry = fn (string $rate) => $this->books->journal()->on('2027-01-15')->debit('rent_expense', usd('10'), rate: $rate)->credit('main_bank', usd('10'), rate: $rate);

    expect($this->approvals->post($entry('50'))->isPosted())->toBeTrue()->and($this->approvals->post($entry('50.1'))->isPosted())->toBeFalse();
});

it('refuses who may not approve', function (?string $actor, string $amount, string $message) {
    $entry = ($this->submitted)($amount);
    signIn($actor);

    expect(fn () => $this->approvals->approve($entry))->toThrow(ApprovalDenied::class, $message)
        ->and($entry->fresh()->status)->toBe(EntryStatus::Pending);
})->with([
    'nobody' => [null, '1', 'nobody is signed in'],
    'the one who wrote it' => ['mona', '1', 'of their own'],
    'somebody else' => ['tarek', '1', '[tarek] is not an approver'],
    'above their limit' => ['bassem', '1000.01', 'only approve up to 1000.00 EGP'],
]);

it('accepts an approver exactly at the limit', function () {
    $entry = ($this->submitted)('1000');
    signIn('bassem');

    expect($this->approvals->approve($entry)->isPosted())->toBeTrue();
});

it('does not let an approver approve an entry of their own', function (Closure $write) {
    $entry = $write->bindTo($this)();
    signIn('dina');

    expect(fn () => $this->approvals->approve($entry))->toThrow(ApprovalDenied::class, 'of their own');
})->with([
    'written and submitted' => [function () {
        signIn('dina');

        return $this->approvals->post(($this->entry)());
    }],
    'submitted by somebody else' => [function () {
        signIn('dina');
        $draft = ($this->entry)()->saveDraft();
        signIn('mona');

        return $this->approvals->submit($draft);
    }],
    'written by somebody else' => [function () {
        $draft = ($this->entry)()->saveDraft();
        signIn('dina');

        return $this->approvals->submit($draft);
    }],
]);

it('can take an approver back', function () {
    $entry = ($this->submitted)();
    $this->approvals->disallow('dina');
    $this->approvals->disallow('nobody');
    signIn('dina');

    expect(fn () => $this->approvals->approve($entry))->toThrow(ApprovalDenied::class, 'not an approver')
        ->and(AuditEvent::query()->where('event', 'approver.disallowed')->count())->toBe(1);

    $this->approvals->allow('dina', egp('50'));
    $this->approvals->allow('dina', egp('100'));
    expect($this->approvals->approve($entry)->isPosted())->toBeTrue()->and(Approver::query()->count())->toBe(2);
});

it('rejects with a reason, and accepts it when it comes back', function () {
    Event::fake([EntryRejected::class]);
    $entry = ($this->submitted)();
    signIn('bassem');
    expect(fn () => $this->approvals->reject($entry, ' '))->toThrow(InvalidApproval::class, 'reason');

    $draft = $this->approvals->reject($entry, 'Wrong month');

    expect($draft->fresh()->only(['status', 'submitted_by', 'submitted_at', 'approved_by']))->toBe(['status' => EntryStatus::Draft, 'submitted_by' => null, 'submitted_at' => null, 'approved_by' => null])
        ->and(AuditEvent::query()->where('event', 'entry.rejected')->sole()->payload)->toEqual(['reason' => 'Wrong month', 'submitted_by' => 'mona'])
        ->and(fn () => $this->approvals->approve($draft))->toThrow(EntryNotPending::class)
        ->and(fn () => $this->approvals->reject($draft, 'x'))->toThrow(EntryNotPending::class);
    Event::assertDispatched(EntryRejected::class, fn (EntryRejected $event) => $event->reason === 'Wrong month' && $event->submittedBy === 'mona');

    signIn('mona');
    $this->approvals->submit($draft);
    signIn('bassem');
    expect($this->approvals->approve($draft)->isPosted())->toBeTrue();
});

it('stays pending when it cannot be posted yet', function () {
    $entry = ($this->submitted)();
    setPeriodStatus($this->books->periods()->on('2027-01-15'), 'soft_closed');
    signIn('dina');

    expect(fn () => $this->approvals->approve($entry))->toThrow(PeriodClosed::class)
        ->and($entry->fresh()->only(['status', 'approved_by']))->toBe(['status' => EntryStatus::Pending, 'approved_by' => null])
        ->and($this->approvals->approve($entry, allowSoftClosed: true)->isPosted())->toBeTrue();
});

it('asks again before posting to a control account', function () {
    $ali = Customer::query()->create(['name' => 'Ali']);
    $entry = $this->approvals->post($this->books->journal()->on('2027-01-15')->allowControlAccounts()->debit('accounts_receivable', egp('5'), $ali)->credit('capital', egp('5')));
    signIn('dina');

    expect(fn () => $this->approvals->approve($entry))->toThrow(ControlAccountProtected::class)
        ->and($this->approvals->approve($entry, allowControlAccounts: true)->isPosted())->toBeTrue();
});

it('returns the same entry to a retry', function () {
    $post = fn (string $amount = '100') => $this->approvals->post(($this->entry)($amount)->idempotencyKey('k'));
    $first = $post();

    expect($post()->is($first))->toBeTrue()->and(fn () => $post('101'))->toThrow(IdempotencyConflict::class);

    signIn('dina');
    $this->approvals->approve($first);
    expect($post()->isPosted())->toBeTrue()->and(JournalEntry::query()->count())->toBe(1);
});

it('tells whether entries of a list need approval', function () {
    ($this->submitted)('100');
    ($this->submitted)('600');
    $this->approvals->requireAbove(egp('500'));

    expect($this->approvals->pending()->orderBy('id')->get()->map(fn (JournalEntry $entry) => $this->approvals->isNeededFor($entry))->all())->toBe([false, true]);
});

it('takes an approver to reverse what needed approval', function () {
    $entry = ($this->submitted)('1500');
    signIn('dina');
    $this->approvals->approve($entry);

    foreach (['mona' => 'of their own', 'bassem' => 'only approve up to', 'tarek' => 'not an approver'] as $actor => $message) {
        signIn($actor);
        expect(fn () => $this->books->reverse($entry->fresh()))->toThrow(ApprovalDenied::class, $message);
    }

    signIn('dina');
    expect($this->books->reverse($entry->fresh())->isPosted())->toBeTrue();
});

it('lets anybody reverse what needed no approval', function () {
    $this->approvals->requireAbove(egp('500'));
    $entry = ($this->entry)()->post();

    expect($this->books->reverse($entry)->isPosted())->toBeTrue();
});

it('leaves alone what was decided somewhere else', function () {
    $ali = Customer::query()->create(['name' => 'Ali']);
    $invoice = $this->books->documents()->invoice($ali, 'EGP')->on('2027-01-20')->line('Work', '100')->issue();
    $this->books->payments()->receive($ali, egp('100'))->on('2027-01-21')->through('main_cash')->against($invoice)->post();
    $this->books->yearEnd()->close($this->books->periods()->on('2027-01-01')->fiscalYear);

    expect(JournalEntry::query()->where('status', '!=', EntryStatus::Posted)->exists())->toBeFalse()
        ->and($this->books->balance('3201')->base->amount())->toBe('100.00');
});

it('holds what a recurring entry, a deferral or an allocation posts', function () {
    $this->books->recurring()->create('Rent', ($this->entry)());
    $insurance = $this->books->deferrals()->create('Insurance', DeferralKind::PrepaidExpense, 'rent_expense', egp('1200'), '2027-01-01', '2027-12-31');
    signIn(null);
    $this->artisan('accounting:recurring', ['--until' => '2027-01-31'])
        ->expectsOutputToContain('posted 0 recurring entries, and 1 wait to be posted.')
        ->expectsOutputToContain('posted 0 deferrals, and 1 wait to be posted.')
        ->assertSuccessful();

    expect($this->books->deferrals()->run('2027-01-31')->entries)->toBe([])
        ->and($this->books->deferrals()->outstanding($insurance)->amount())->toBe('1200.00')
        ->and(fn () => $this->books->deferrals()->finish($insurance, '2027-02-01'))->toThrow(InvalidDeferral::class, 'still waiting');

    // The scheduler wrote them, but it was Mona's plan.
    signIn('mona');
    $this->approvals->allow('mona');
    [$rent, $part] = $this->approvals->pending()->orderBy('id')->get()->all();
    expect(fn () => $this->approvals->approve($rent))->toThrow(ApprovalDenied::class, 'of their own')
        ->and(fn () => $this->approvals->approve($part))->toThrow(ApprovalDenied::class, 'of their own');

    signIn('dina');
    $this->approvals->approve($rent);
    $this->books->ledger()->deleteDraft($this->approvals->reject($part, 'Not yet'));

    // The month is free again.
    expect($this->books->deferrals()->outstanding($insurance)->amount())->toBe('1200.00')
        ->and($this->books->deferrals()->run('2027-01-31')->waiting())->toHaveCount(1);
});

it('does not allocate twice while an entry is waiting', function () {
    $this->books->features()->enable('allocations');
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'A', 'A');
    $this->approvals->requireAbove(egp('100'));
    ($this->entry)('100')->post();
    $this->approvals->requireAbove(egp('0'));
    $rest = $this->books->allocations()->create('Rest', ['5200'], 'cost_center', null, ['A' => 1]);
    $post = fn () => $this->books->allocations()->post($rest, '2027-01-01', '2027-01-31');
    $entry = $post();
    expect($entry->status)->toBe(EntryStatus::Pending)->and($post)->toThrow(InvalidAllocation::class, 'still waiting');

    signIn('mona');
    expect(fn () => $this->approvals->approve($entry))->toThrow(ApprovalDenied::class, 'of their own');
    signIn('dina');
    $this->approvals->approve($entry);
    expect($post())->toBeNull();
});

it('refuses limits that make no sense', function (Closure $set, string $exception) {
    expect(fn () => $set->bindTo($this)())->toThrow($exception);
})->with([
    'below zero' => [fn () => $this->approvals->requireAbove(egp('-1')), InvalidApproval::class],
    'in another currency' => [fn () => $this->approvals->requireAbove(usd('1')), InvalidApproval::class],
    'for a journal that is not there' => [fn () => $this->approvals->requireAbove(egp('1'), 'XXX'), JournalNotFound::class],
    'of an approver' => [fn () => $this->approvals->allow('x', usd('1')), InvalidApproval::class],
]);

it('stays within its entity', function () {
    $entry = ($this->submitted)();
    $other = Books::open('OTHER')->approvals();
    signIn('dina');

    expect($other->pending()->exists())->toBeFalse()
        ->and(fn () => $other->approve($entry))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->reject($entry, 'x'))->toThrow(EntityMismatch::class);
});

it('says so when the draft is gone', function () {
    $draft = ($this->entry)()->saveDraft();
    $this->books->ledger()->deleteDraft($draft);

    expect(fn () => $this->approvals->submit($draft))->toThrow(EntryNotDraft::class, 'no longer exists');
});

it('is only switched off when nothing waits', function () {
    $entry = ($this->submitted)();
    expect(fn () => $this->books->features()->disable('approvals'))->toThrow(FeatureInUse::class, 'waiting for approval');

    signIn('dina');
    $this->approvals->reject($entry, 'x');
    $this->books->features()->disable('approvals');

    expect(($this->entry)()->post()->isPosted())->toBeTrue()
        ->and(fn () => $this->approvals->submit($entry))->toThrow(FeatureDisabled::class);
});
