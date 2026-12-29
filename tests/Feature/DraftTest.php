<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotPostable;
use MohamedMoussaSoli\Accounting\Exceptions\ControlAccountProtected;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntryNotDraft;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Exceptions\UnbalancedEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountBalance;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->draft = fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('10'))->saveDraft();
});

it('keeps a draft out of the ledger until it is posted', function () {
    $draft = ($this->draft)();

    expect($draft->isPosted())->toBeFalse()
        ->and($draft->number)->toBeNull()
        ->and($draft->total)->toBe(1000)
        ->and(AccountBalance::query()->count())->toBe(0)
        ->and($this->books->balance('1101')->base->isZero())->toBeTrue()
        ->and($this->books->balance('1101', '2027-01-15')->base->isZero())->toBeTrue();

    $posted = $this->books->ledger()->postDraft($draft);

    expect($posted->id)->toBe($draft->id)
        ->and($posted->number)->toBe('GEN-2027-000001')
        ->and($posted->lines()->count())->toBe(2)
        ->and($this->books->balance('1101')->base->amount())->toBe('10.00');
});

it('may be saved unbalanced but not posted so', function () {
    $draft = $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('9'))->saveDraft();

    expect(fn () => $this->books->ledger()->postDraft($draft))->toThrow(UnbalancedEntry::class)
        ->and($draft->refresh()->isPosted())->toBeFalse();

    $draft->lines()->where('credit', 900)->sole()->update(['credit' => 1000, 'base_credit' => 1000]);

    expect($this->books->ledger()->postDraft($draft)->isPosted())->toBeTrue();
});

it('keeps the amounts and rates it was saved with', function () {
    $draft = $this->books->journal()->on('2027-01-01')->memo('Split')
        ->debit('main_bank', usd('100'), rate: '48.335', description: 'Bank')
        ->credit('sales_revenue', usd('33.33'), rate: '48.335')
        ->credit('sales_revenue', usd('33.33'), rate: '48.335')
        ->credit('sales_revenue', usd('33.34'), rate: '48.335')
        ->saveDraft();

    $posted = $this->books->ledger()->postDraft($draft);

    expect($posted->lines()->count())->toBe(5)
        ->and($posted->total)->toBe(483351)
        ->and($posted->memo)->toBe('Split')
        ->and($posted->lines()->first()->description)->toBe('Bank');
});

it('is checked again when posted', function () {
    $draft = ($this->draft)();
    $this->books->accounts()->update('1101', ['is_active' => false]);
    expect(fn () => $this->books->ledger()->postDraft($draft))->toThrow(AccountNotPostable::class);

    $this->books->accounts()->update('1101', ['is_active' => true]);
    $this->books->periods()->softClose($this->books->periods()->on('2027-01-01'));
    expect(fn () => $this->books->ledger()->postDraft($draft))->toThrow(PeriodClosed::class)
        ->and($this->books->ledger()->postDraft($draft, allowSoftClosed: true)->isPosted())->toBeTrue();
});

it('can wait in a future or soft closed period, not in a closed one', function (string $status, bool $possible) {
    setPeriodStatus($this->books->periods()->on('2027-01-01'), $status);

    $possible
        ? expect(($this->draft)()->isPosted())->toBeFalse()
        : expect($this->draft)->toThrow(PeriodClosed::class);
})->with([['future', true], ['soft_closed', true], ['closed', false]]);

it('needs the same permission for control accounts twice', function () {
    $draft = $this->books->journal()->on('2027-01-01')->allowControlAccounts()
        ->debit('accounts_receivable', egp('10'), party: Customer::query()->create(['name' => 'Ali']))
        ->credit('sales_revenue', egp('10'))
        ->saveDraft();

    expect(fn () => $this->books->ledger()->postDraft($draft))->toThrow(ControlAccountProtected::class)
        ->and($this->books->ledger()->postDraft($draft, allowControlAccounts: true)->isPosted())->toBeTrue();
});

it('can be deleted, once', function () {
    $draft = ($this->draft)();
    $stale = JournalEntry::query()->find($draft->id);

    $this->books->ledger()->deleteDraft($draft);

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(JournalLine::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('event', 'entry.draft_deleted')->sole()->payload)->toBe(['total' => '10.00 EGP'])
        ->and(fn () => $this->books->ledger()->deleteDraft($stale))->toThrow(EntryNotDraft::class)
        ->and(fn () => $this->books->ledger()->postDraft($stale))->toThrow(EntryNotDraft::class);
});

it('cannot be posted twice or deleted after posting, even from a stale copy', function () {
    $draft = ($this->draft)();
    $stale = JournalEntry::query()->find($draft->id);
    $this->books->ledger()->postDraft($draft);

    expect(fn () => $this->books->ledger()->postDraft($stale))->toThrow(EntryNotDraft::class)
        ->and(fn () => $this->books->ledger()->deleteDraft($stale))->toThrow(EntryNotDraft::class)
        ->and(DB::table('acc_journal_lines')->count())->toBe(2);
});

it('shares its idempotency key', function () {
    $build = fn (string $amount = '1') => $this->books->journal()->on('2027-01-01')->idempotencyKey('k')->debit('main_cash', egp($amount))->credit('capital', egp($amount));
    $draft = $build()->saveDraft();

    expect($build()->saveDraft()->id)->toBe($draft->id)
        ->and(fn () => $build('2')->saveDraft())->toThrow(IdempotencyConflict::class)
        ->and(fn () => $build()->post())->toThrow(IdempotencyConflict::class, 'draft');

    $this->books->ledger()->postDraft($draft);

    expect($build()->post()->id)->toBe($draft->id);
});

it('belongs to one entity', function () {
    $draft = ($this->draft)();
    $other = Books::open('OTHER')->ledger();

    expect(fn () => $other->postDraft($draft))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->deleteDraft($draft))->toThrow(EntityMismatch::class);
});
