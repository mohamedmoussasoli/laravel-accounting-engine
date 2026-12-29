<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Models\CurrencyRecord;
use MohamedMoussaSoli\Accounting\Core\Money\CurrencyRepository;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotPostable;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\ControlAccountProtected;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyLocked;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\ImmutableEntry;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntry;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidJournal;
use MohamedMoussaSoli\Accounting\Exceptions\JournalNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\MoneyOverflow;
use MohamedMoussaSoli\Accounting\Exceptions\PartyRequired;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\UnbalancedEntry;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Events\JournalEntryPosted;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountBalance;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Supplier;

beforeEach(function () {
    $this->books = Books::open();
});

function lineRows(JournalEntry $entry): array
{
    return $entry->lines()->with('account')->get()->map(fn (JournalLine $line) => [
        $line->account->code, $line->currency, $line->debit, $line->credit, $line->base_debit, $line->base_credit,
    ])->all();
}

it('posts a balanced entry', function () {
    $this->actingAs((new User)->forceFill(['id' => 7]));

    $entry = $this->books->journal()
        ->on('2027-01-15')
        ->memo('Freight')
        ->debit('freight_expense', egp('1500'), description: 'To Alexandria')
        ->credit('main_cash', egp('1500'))
        ->post();

    expect($entry->refresh()->only(['number', 'status', 'type', 'memo', 'total', 'base_currency', 'is_adjusting', 'created_by', 'posted_by', 'sequence_value']))->toBe([
        'number' => 'GEN-2027-000001', 'status' => EntryStatus::Posted, 'type' => EntryType::Standard, 'memo' => 'Freight',
        'total' => 150000, 'base_currency' => 'EGP', 'is_adjusting' => false, 'created_by' => '7', 'posted_by' => '7', 'sequence_value' => 1,
    ])->and($entry->entry_date->format('Y-m-d'))->toBe('2027-01-15')
        ->and($entry->period->number)->toBe(1)
        ->and($entry->posted_at)->not->toBeNull()
        ->and((string) $entry->totalMoney())->toBe('1500.00 EGP')
        ->and($entry->entity->code)->toBe('ACME')
        ->and(lineRows($entry))->toBe([
            ['5230', 'EGP', 150000, 0, 150000, 0],
            ['1101', 'EGP', 0, 150000, 0, 150000],
        ])
        ->and($entry->lines->first()->only(['exchange_rate', 'rate_source', 'description']))->toBe(['exchange_rate' => '1', 'rate_source' => 'identity', 'description' => 'To Alexandria'])
        ->and(AuditEvent::query()->where('event', 'entry.posted')->sole()->only(['actor_id', 'payload']))
        ->toEqual(['actor_id' => '7', 'payload' => ['number' => 'GEN-2027-000001', 'total' => '1500.00 EGP']]);
});

it('accepts accounts, several lines and a party of the host application', function () {
    $customer = Customer::query()->create(['name' => 'Ali']);

    $entry = $this->books->journal()->on('2027-01-15')->allowControlAccounts()->source($customer)
        ->debit($this->books->account('1201'), egp('114'), party: $customer)
        ->credit('sales_revenue', egp('100'))
        ->credit('vat_output', egp('14'))
        ->post();

    expect($entry->lines()->first()->party->is($customer))->toBeTrue()
        ->and($entry->source->is($customer))->toBeTrue()
        ->and($entry->lines()->first()->side())->toBe(Side::Debit)
        ->and((string) $entry->lines()->first()->money())->toBe('114.00 EGP');
});

it('refuses an entry that does not balance', function (string $debit, string $credit, string $message) {
    expect(fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', egp($debit))->credit('capital', egp($credit))->post())
        ->toThrow(UnbalancedEntry::class, $message)
        ->and(JournalEntry::query()->count())->toBe(0);
})->with([
    ['100', '99.99', 'Debits are higher by 0.01 EGP'],
    ['99.99', '100', 'Credits are higher by 0.01 EGP'],
]);

it('refuses a malformed entry', function (Closure $build, string $exception) {
    expect(fn () => $build($this->books->journal(), $this->books)->post())->toThrow($exception)
        ->and(JournalEntry::query()->count())->toBe(0);
})->with([
    'no lines' => [fn ($journal) => $journal->on('2027-01-01'), InvalidEntry::class],
    'one line' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', egp('1')), InvalidEntry::class],
    'no date' => [fn ($journal) => $journal->debit('main_cash', egp('1'))->credit('capital', egp('1')), InvalidEntry::class],
    'zero amount' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', egp('0'))->credit('capital', egp('0')), InvalidEntry::class],
    'negative amount' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', egp('-1'))->credit('capital', egp('-1')), InvalidEntry::class],
    'unmapped role' => [fn ($journal) => $journal->on('2027-01-01')->debit('nothing', egp('1'))->credit('capital', egp('1')), AccountRoleNotMapped::class],
    'group account' => [fn ($journal, $books) => $journal->on('2027-01-01')->debit($books->account('1100'), egp('1'))->credit('capital', egp('1')), AccountNotPostable::class],
    'no period' => [fn ($journal) => $journal->on('2030-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1')), PeriodNotFound::class],
    'control account' => [fn ($journal) => $journal->on('2027-01-01')->debit('accounts_receivable', egp('1'))->credit('capital', egp('1')), ControlAccountProtected::class],
    'control account without a party' => [fn ($journal) => $journal->on('2027-01-01')->allowControlAccounts()->debit('accounts_receivable', egp('1'))->credit('capital', egp('1')), PartyRequired::class],
    'unsaved party' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', egp('1'), party: new Customer)->credit('capital', egp('1')), InvalidEntry::class],
    'unsaved source' => [fn ($journal) => $journal->on('2027-01-01')->source(new Customer)->debit('main_cash', egp('1'))->credit('capital', egp('1')), InvalidEntry::class],
    'empty idempotency key' => [fn ($journal) => $journal->on('2027-01-01')->idempotencyKey('')->debit('main_cash', egp('1'))->credit('capital', egp('1')), InvalidEntry::class],
    'long idempotency key' => [fn ($journal) => $journal->on('2027-01-01')->idempotencyKey(str_repeat('x', 192))->debit('main_cash', egp('1'))->credit('capital', egp('1')), InvalidEntry::class],
]);

it('refuses inactive accounts and accounts of another entity', function () {
    $foreign = Books::open('OTHER')->account('1101');
    $this->books->accounts()->update('1101', ['is_active' => false]);

    expect(fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post())->toThrow(AccountNotPostable::class, 'inactive')
        ->and(fn () => $this->books->journal()->on('2027-01-01')->debit($foreign, egp('1'))->credit('capital', egp('1'))->post())->toThrow(EntityMismatch::class);
});

it('refuses an account that was deleted meanwhile', function () {
    $spare = $this->books->accounts()->create('9999', 'Spare', AccountType::Asset);
    $this->books->accounts()->delete('9999');

    $this->books->journal()->on('2027-01-01')->debit($spare, egp('1'))->credit('capital', egp('1'))->post();
})->throws(AccountNotPostable::class, 'no longer exists');

it('only posts to an open period', function (string $status, bool $allowed) {
    setPeriodStatus($this->books->periods()->on('2027-01-01'), $status);

    $journal = fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'));

    expect(fn () => $journal()->post())->toThrow(PeriodClosed::class, $status);

    $allowed
        ? expect($journal()->allowSoftClosed()->post()->isPosted())->toBeTrue()
        : expect(fn () => $journal()->allowSoftClosed()->post())->toThrow(PeriodClosed::class);
})->with([['future', false], ['soft_closed', true], ['closed', false]]);

it('posts adjustments to the adjusting period', function () {
    $this->books->periods()->close($this->books->periods()->on('2027-12-31'));

    $entry = $this->books->journal()->on('2027-12-31')->adjusting()->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();

    expect($entry->period->number)->toBe(13)->and($entry->is_adjusting)->toBeTrue();
});

it('lets opening balances reach control accounts', function () {
    $customer = Customer::query()->create(['name' => 'Ali']);

    $entry = $this->books->journal()->on('2027-01-01')->opening()
        ->debit('accounts_receivable', egp('500'), party: $customer)
        ->credit('opening_balances', egp('500'))
        ->post();

    expect($entry->type)->toBe(EntryType::Opening);
});

// ---- numbering

it('numbers each journal and year without gaps', function () {
    $this->books->journals()->create('SAL', 'Sales');
    $this->books->periods()->createYear('2028-01-01');

    $post = fn (string $journal, string $date) => $this->books->journal($journal)->on($date)->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post()->number;

    $first = $post('GEN', '2027-01-01');

    try {
        DB::transaction(function () use ($post): void {
            $post('GEN', '2027-01-01');
            throw new RuntimeException('host failure');
        });
    } catch (RuntimeException) {
    }

    expect([$first, $post('GEN', '2027-05-01'), $post('SAL', '2027-01-01'), $post('GEN', '2028-01-01')])
        ->toBe(['GEN-2027-000001', 'GEN-2027-000002', 'SAL-2027-000001', 'GEN-2028-000001']);
});

it('keeps numbers unique for any format', function () {
    $this->books->journals()->create('SAL', 'Sales');
    config(['accounting.entries.number_format' => '{number}', 'accounting.entries.number_padding' => 3]);

    $post = fn (string $journal) => $this->books->journal($journal)->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post()->number;

    expect([$post('GEN'), $post('SAL'), $post('GEN')])->toBe(['001', '002', '003']);
});

it('validates journals', function () {
    expect(fn () => $this->books->journals()->create('GEN', 'Again'))->toThrow(InvalidJournal::class, 'already used')
        ->and(fn () => $this->books->journals()->create('sal', 'x'))->toThrow(InvalidJournal::class)
        ->and(fn () => $this->books->journal('NOPE')->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post())->toThrow(JournalNotFound::class);
});

// ---- currencies

it('converts foreign lines and freezes the rate', function () {
    $this->books->rates()->set('USD', 'EGP', '48', '2027-01-10', source: 'cbe');

    $entry = $this->books->journal()->on('2027-01-12')->debit('main_bank', usd('1000'))->credit('sales_revenue', usd('1000'))->post();
    $this->books->rates()->set('USD', 'EGP', '60', '2027-01-10');

    expect(lineRows($entry))->toBe([
        ['1110', 'USD', 100000, 0, 4800000, 0],
        ['4101', 'USD', 0, 100000, 0, 4800000],
    ])->and($entry->total)->toBe(4800000)
        ->and($entry->lines->first()->only(['exchange_rate', 'rate_source']))->toBe(['exchange_rate' => '48', 'rate_source' => 'cbe'])
        ->and($entry->lines->first()->rate_date->format('Y-m-d'))->toBe('2027-01-10')
        ->and((string) $entry->lines->first()->baseMoney())->toBe('48000.00 EGP');
});

it('takes a rate per line, as text or as an object', function (Closure $rate) {
    $rate = $rate();
    $entry = $this->books->journal()->on('2027-01-12')->debit('main_bank', usd('10'), rate: $rate)->credit('sales_revenue', usd('10'), rate: $rate)->post();

    expect($entry->total)->toBe(48550);
})->with([
    'text' => fn () => '48.55',
    'object' => fn () => ExchangeRate::of('USD', 'EGP', '48.55', '2027-01-11'),
]);

it('uses the requested rate type', function () {
    $this->books->rates()->set('USD', 'EGP', '48', '2027-01-01');
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-01', type: 'closing');

    $entry = $this->books->journal()->on('2027-01-01')->rateType('closing')->debit('main_bank', usd('1'))->credit('sales_revenue', usd('1'))->post();

    expect($entry->total)->toBe(5000);
});

it('fails without a rate instead of assuming one', function () {
    $this->books->journal()->on('2027-01-12')->debit('main_bank', usd('1000'))->credit('sales_revenue', usd('1000'))->post();
})->throws(ExchangeRateNotFound::class);

it('posts the rounding difference to its own account', function (Closure $build, array $roundingLine) {
    $this->books->rates()->set('USD', 'EGP', '48.335', '2027-01-01');

    $entry = $build($this->books->journal()->on('2027-01-01'))->post();
    $rows = lineRows($entry);

    expect(end($rows))->toBe($roundingLine)
        ->and(array_sum(array_column($rows, 4)))->toBe(array_sum(array_column($rows, 5)))
        ->and($entry->lines->last()->rate_source)->toBe('rounding')
        ->and($entry->total)->toBe(483351);
})->with([
    // 100.00 x 48.335 = 4833.50, but its three parts convert to 4833.51.
    'debits lower' => [
        fn ($journal) => $journal->debit('main_bank', usd('100'))->credit('sales_revenue', usd('33.33'))->credit('sales_revenue', usd('33.33'))->credit('sales_revenue', usd('33.34')),
        ['5320', 'EGP', 1, 0, 1, 0],
    ],
    'credits lower' => [
        fn ($journal) => $journal->credit('main_bank', usd('100'))->debit('general_expense', usd('33.33'))->debit('general_expense', usd('33.33'))->debit('general_expense', usd('33.34')),
        ['5320', 'EGP', 0, 1, 0, 1],
    ],
]);

it('needs the rounding role only when there is a difference', function () {
    DB::table('acc_account_roles')->where('role', 'fx_rounding')->delete();
    $this->books->rates()->set('USD', 'EGP', '48.335', '2027-01-01');

    $this->books->journal()->on('2027-01-01')->debit('main_bank', usd('100'))->credit('sales_revenue', usd('100'))->post();

    expect(fn () => $this->books->journal()->on('2027-01-01')->debit('main_bank', usd('100'))->credit('sales_revenue', usd('33.33'))->credit('sales_revenue', usd('33.33'))->credit('sales_revenue', usd('33.34'))->post())
        ->toThrow(AccountRoleNotMapped::class, 'fx_rounding');
});

it('tolerates half a minor unit per converted line and no more', function () {
    $transfer = fn (string $received) => $this->books->journal()->on('2027-01-01')
        ->debit('main_cash', egp($received))
        ->credit('main_bank', usd('50'), rate: '48.335')
        ->credit('main_bank', usd('50'), rate: '48.335')
        ->post();

    // Two converted lines: at most one minor unit.
    expect($transfer('4833.50')->lines()->count())->toBe(3)
        ->and($transfer('4833.51')->lines()->count())->toBe(4)
        ->and($transfer('4833.49')->lines()->count())->toBe(4)
        ->and(fn () => $transfer('4833.52'))->toThrow(UnbalancedEntry::class, '0.02 EGP')
        ->and(fn () => $transfer('4833.48'))->toThrow(UnbalancedEntry::class);
});

it('has no tolerance in the currency of the entry', function () {
    $this->books->journal()->on('2027-01-01')
        ->debit('main_bank', Money::of('100', 'JPY'), rate: '0.0001')
        ->credit('sales_revenue', Money::of('99', 'JPY'), rate: '0.0001')
        ->post();
})->throws(UnbalancedEntry::class, '1 JPY');

it('records an exact base amount without any tolerance', function () {
    $entry = $this->books->journal()->on('2027-01-01')
        ->debit('main_cash', egp('48512.37'))
        ->credit('main_bank', usd('1000'), base: egp('48512.37'))
        ->post();

    expect($entry->lines->last()->only(['exchange_rate', 'rate_source']))->toBe(['exchange_rate' => '48.51237', 'rate_source' => 'amount'])
        ->and(fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('48512.38'))->credit('main_bank', usd('1000'), base: egp('48512.37'))->post())
        ->toThrow(UnbalancedEntry::class);
});

it('keeps an amount too small to have a base value', function () {
    $entry = $this->books->journal()->on('2027-01-01')
        ->debit('main_bank', Money::of('1', 'JPY'), rate: '0.0001')
        ->credit('sales_revenue', Money::of('1', 'JPY'), rate: '0.0001')
        ->post();

    expect($entry->total)->toBe(0)->and($this->books->balance('1110')->in('JPY')->amount())->toBe('1');
});

it('refuses contradicting currency instructions', function (Closure $line, string $exception) {
    $line = $line();

    expect(fn () => $this->books->journal()->on('2027-01-01')->debit('main_bank', ...$line)->credit('sales_revenue', ...$line)->post())->toThrow($exception);
})->with([
    'rate and base' => [fn () => ['amount' => usd('1'), 'rate' => '48', 'base' => egp('48')], InvalidEntry::class],
    'base in another currency' => [fn () => ['amount' => usd('1'), 'base' => usd('1')], CurrencyMismatch::class],
    'negative base' => [fn () => ['amount' => usd('1'), 'base' => egp('-1')], InvalidEntry::class],
    'rate to another currency' => [fn () => ['amount' => usd('1'), 'rate' => ExchangeRate::of('USD', 'EUR', '0.9', '2027-01-01')], CurrencyMismatch::class],
    'rate from another currency' => [fn () => ['amount' => usd('1'), 'rate' => ExchangeRate::of('EUR', 'EGP', '50', '2027-01-01')], CurrencyMismatch::class],
    'rate on the base currency' => [fn () => ['amount' => egp('1'), 'rate' => '2'], InvalidEntry::class],
    'other base on the base currency' => [fn () => ['amount' => egp('1'), 'base' => egp('2')], InvalidEntry::class],
]);

it('keeps an account to its own currency', function () {
    $this->books->accounts()->update('1110', ['currency' => 'USD']);

    $post = fn (Money $amount) => $this->books->journal()->on('2027-01-01')->debit('main_bank', $amount, rate: $amount->currency->code === 'EGP' ? null : '48')->credit('capital', $amount, rate: $amount->currency->code === 'EGP' ? null : '48')->post();

    expect($post(usd('1'))->isPosted())->toBeTrue()->and(fn () => $post(egp('1')))->toThrow(CurrencyMismatch::class, 'only accepts USD');
});

it('locks the decimals of a currency at its first use', function () {
    $post = fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();
    $post();

    expect(CurrencyRecord::query()->find('EGP')->minor_units)->toBe(2);

    CurrencyRecord::query()->whereKey('EGP')->update(['minor_units' => 3]);

    expect($post)->toThrow(CurrencyLocked::class)
        ->and(fn () => app(CurrencyRepository::class)->lock(usd('1')->currency))->not->toThrow(CurrencyLocked::class);
});

it('refuses totals that would overflow', function () {
    $huge = Money::ofMinor(PHP_INT_MAX, 'EGP');
    $post = fn () => $this->books->journal()->on('2027-01-01')->debit('main_cash', $huge)->credit('capital', $huge)->post();
    $post();

    expect($post)->toThrow(MoneyOverflow::class)->and(JournalEntry::query()->count())->toBe(1);
});

// ---- idempotency

it('returns the first entry for a repeated key', function () {
    $post = fn (string $memo = 'a') => $this->books->journal()->on('2027-01-01')->idempotencyKey('inv-1')->memo($memo)
        ->debit('main_bank', usd('1'))->credit('capital', usd('1'))->post();

    $this->books->rates()->set('USD', 'EGP', '48', '2027-01-01');
    $first = $post();

    DB::table('acc_exchange_rates')->delete();
    $this->books->periods()->close($this->books->periods()->on('2027-01-01'));
    Event::fake([JournalEntryPosted::class]);

    expect($post('another memo')->id)->toBe($first->id)->and(JournalEntry::query()->count())->toBe(1);
    Event::assertNotDispatched(JournalEntryPosted::class);
});

it('ignores the order of the lines of a retry', function () {
    $first = $this->books->journal()->on('2027-01-01')->idempotencyKey('k')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();
    $second = $this->books->journal()->on('2027-01-01')->idempotencyKey('k')->credit('capital', egp('1'))->debit('main_cash', egp('1'))->post();

    expect($second->id)->toBe($first->id);
});

it('refuses the same key for something else', function (Closure $build) {
    $party = Customer::query()->create(['name' => 'Ali']);
    $start = fn () => $this->books->journal()->idempotencyKey('k');
    $start()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();

    $build($start(), $party, $this->books)->post();
})->with([
    'amount' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', egp('2'))->credit('capital', egp('2'))],
    'currency' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', usd('1'))->credit('capital', usd('1'))],
    'date' => [fn ($journal) => $journal->on('2027-01-02')->debit('main_cash', egp('1'))->credit('capital', egp('1'))],
    'account' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_bank', egp('1'))->credit('capital', egp('1'))],
    'side' => [fn ($journal) => $journal->on('2027-01-01')->credit('main_cash', egp('1'))->debit('capital', egp('1'))],
    'party' => [fn ($journal, $party) => $journal->on('2027-01-01')->debit('main_cash', egp('1'), party: $party)->credit('capital', egp('1'))],
    'rate' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', egp('1'), rate: '1')->credit('capital', egp('1'))],
    'base' => [fn ($journal) => $journal->on('2027-01-01')->debit('main_cash', egp('1'), base: egp('1'))->credit('capital', egp('1'))],
    'adjusting' => [fn ($journal) => $journal->on('2027-01-01')->adjusting()->debit('main_cash', egp('1'))->credit('capital', egp('1'))],
    'type' => [fn ($journal) => $journal->on('2027-01-01')->opening()->debit('main_cash', egp('1'))->credit('capital', egp('1'))],
    'journal' => [fn ($journal, $party, $books) => $books->journal($books->journals()->create('CASH', 'Cash')->code)->idempotencyKey('k')->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))],
    'rate type' => [fn ($journal) => $journal->on('2027-01-01')->rateType('closing')->debit('main_cash', egp('1'))->credit('capital', egp('1'))],
])->throws(IdempotencyConflict::class);

it('scopes idempotency keys to the entity', function () {
    $other = Books::open('OTHER');
    $post = fn ($books) => $books->journal()->on('2027-01-01')->idempotencyKey('k')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();

    expect($post($this->books)->id)->not->toBe($post($other)->id);
});

// ---- atomicity and events

it('leaves nothing behind when the host transaction rolls back', function () {
    Event::fake([JournalEntryPosted::class]);

    try {
        DB::transaction(function (): void {
            $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();
            throw new RuntimeException('host failure');
        });
    } catch (RuntimeException) {
    }

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(JournalLine::query()->count())->toBe(0)
        ->and(AccountBalance::query()->count())->toBe(0)
        ->and(AuditEvent::query()->where('event', 'entry.posted')->count())->toBe(0);
    Event::assertNotDispatched(JournalEntryPosted::class);
});

it('lets the host transaction survive a refused entry', function () {
    DB::transaction(function (): void {
        Customer::query()->create(['name' => 'Kept']);

        try {
            $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('2'))->credit('capital', egp('1'))->post();
        } catch (UnbalancedEntry) {
        }
    });

    expect(Customer::query()->count())->toBe(1)->and(JournalEntry::query()->count())->toBe(0);
});

it('announces a posted entry', function () {
    Event::fake([JournalEntryPosted::class]);
    $entry = $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();

    Event::assertDispatched(fn (JournalEntryPosted $event) => $event->entry->is($entry));
});

it('refuses to change or delete a posted entry', function () {
    $entry = $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();
    $line = $entry->lines()->first();

    expect(fn () => $entry->update(['memo' => 'x']))->toThrow(ImmutableEntry::class)
        ->and(fn () => $entry->delete())->toThrow(ImmutableEntry::class)
        ->and(fn () => $line->update(['debit' => 5]))->toThrow(ImmutableEntry::class)
        ->and(fn () => $line->delete())->toThrow(ImmutableEntry::class)
        ->and(fn () => $line->replicate()->save())->toThrow(ImmutableEntry::class);
});

it('exposes the context of an error for logging', function () {
    try {
        $this->books->roles()->resolve('nothing');
    } catch (AccountRoleNotMapped $exception) {
        expect($exception->context())->toBe(['entity' => 'ACME', 'role' => 'nothing']);
    }
});

it('compares everything a retry says about its lines', function (Closure $first, Closure $second) {
    $parties = [Customer::query()->create(['name' => 'Ali']), Customer::query()->create(['name' => 'Mona'])];
    $post = fn (Closure $line) => $line($this->books->journal()->idempotencyKey('k')->on('2027-01-01'), $parties)->post();
    $entry = $post($first);

    expect($post($first)->id)->toBe($entry->id)
        ->and(fn () => $post($second))->toThrow(IdempotencyConflict::class);
})->with([
    'party' => [
        fn ($journal, $parties) => $journal->debit('main_cash', egp('1'), party: $parties[0])->credit('capital', egp('1')),
        fn ($journal, $parties) => $journal->debit('main_cash', egp('1'), party: $parties[1])->credit('capital', egp('1')),
    ],
    'rate object' => [
        fn ($journal) => $journal->debit('main_cash', usd('1'), rate: ExchangeRate::of('USD', 'EGP', '50', '2027-01-01'))->credit('capital', egp('50')),
        fn ($journal) => $journal->debit('main_cash', usd('1'), rate: ExchangeRate::of('USD', 'EGP', '50.001', '2027-01-01'))->credit('capital', egp('50')),
    ],
    'base' => [
        fn ($journal) => $journal->debit('main_cash', usd('1'), base: egp('50'))->credit('capital', egp('50')),
        fn ($journal) => $journal->debit('main_cash', usd('1'), base: egp('51'))->credit('capital', egp('51')),
    ],
    'kind of party' => [
        fn ($journal, $parties) => $journal->debit('main_cash', egp('1'), party: $parties[0])->credit('capital', egp('1')),
        fn ($journal, $parties) => $journal->debit('main_cash', egp('1'), party: Supplier::query()->findOrFail($parties[0]->id))->credit('capital', egp('1')),
    ],
    'reference' => [
        fn ($journal) => $journal->debit('main_cash', egp('1'), reference: 'A')->credit('capital', egp('1')),
        fn ($journal) => $journal->debit('main_cash', egp('1'), reference: 'B')->credit('capital', egp('1')),
    ],
    'context' => [
        fn ($journal) => $journal->debit('main_cash', egp('1'), context: ['branch' => 'CAI', 'shift' => '1'])->credit('capital', egp('1')),
        fn ($journal) => $journal->debit('main_cash', egp('1'), context: ['branch' => 'ALX', 'shift' => '1'])->credit('capital', egp('1')),
    ],
]);

it('ignores the order of the context of a retry', function () {
    $post = fn (array $context) => $this->books->journal()->idempotencyKey('k')->on('2027-01-01')->debit('main_cash', egp('1'), context: $context)->credit('capital', egp('1'))->post()->id;

    expect($post(['branch' => 'CAI', 'shift' => '1']))->toBe($post(['shift' => '1', 'branch' => 'CAI']));
});

it('compares the account a retry balances with', function () {
    $post = fn (string $code) => $this->books->journal()->idempotencyKey('k')->on('2027-01-01')->debit('main_cash', egp('1'))->balanceWith($this->books->account($code))->post();
    $entry = $post('1102');

    expect($post('1102')->id)->toBe($entry->id)->and(fn () => $post('4101'))->toThrow(IdempotencyConflict::class);
});

it('knows the side of the smallest line, even one with a base value only', function () {
    $entry = $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('0.01'))->credit('capital', egp('0.01'))->post();
    $sides = fn ($entry) => $entry->lines()->orderBy('line_no')->get()->map(fn ($line) => [$line->line_no, $line->side()->value])->all();
    $tiny = $this->books->journal()->on('2027-01-01')->debit('main_cash', Money::of('1', 'JPY'), base: egp('0'))->credit('capital', Money::of('1', 'JPY'), base: egp('0'))->post();

    expect($sides($entry))->toBe([[1, 'debit'], [2, 'credit']])->and($sides($tiny))->toBe([[1, 'debit'], [2, 'credit']]);
});

it('stores an entry with hundreds of lines', function () {
    $journal = $this->books->journal()->on('2027-01-01');

    foreach (range(1, 120) as $line) {
        $journal->debit('main_cash', Money::ofMinor($line, 'EGP'));
    }

    $entry = $journal->credit('capital', Money::ofMinor(7260, 'EGP'))->post();

    expect($entry->lines()->count())->toBe(121)
        ->and($entry->lines()->orderBy('line_no')->pluck('line_no')->all())->toBe(range(1, 121))
        ->and($this->books->balance('1101')->base->amount())->toBe('72.60');
});
