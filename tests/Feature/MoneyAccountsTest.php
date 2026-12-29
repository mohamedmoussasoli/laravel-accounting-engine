<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InsufficientFunds;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccountKind;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->money = $this->books->moneyAccounts();
    $this->fund = fn ($amount, string $on = '2027-01-10', string $account = 'main_cash') => $this->books->journal()->on($on)->debit($account, $amount, rate: $amount->currency->code === 'EGP' ? null : '50')->credit('capital', $amount, rate: $amount->currency->code === 'EGP' ? null : '50')->post();
    $this->spend = fn ($amount, string $on = '2027-01-10', string $account = 'main_cash') => $this->books->journal()->on($on)->debit('rent_expense', $amount)->credit($account, $amount)->post();
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

it('opens cash boxes and bank accounts', function () {
    $cash = $this->money->openCash('main_cash');
    $bank = $this->money->openBank($this->books->account('1110'), 'usd', bank: 'CIB', number: '100200', overdraft: usd('500'));

    expect($cash->refresh()->only(['kind', 'currency', 'bank', 'number', 'overdraft']))->toBe(['kind' => MoneyAccountKind::Cash, 'currency' => 'EGP', 'bank' => null, 'number' => null, 'overdraft' => 0])
        ->and($bank->refresh()->only(['kind', 'currency', 'bank', 'number', 'overdraft']))->toBe(['kind' => MoneyAccountKind::Bank, 'currency' => 'USD', 'bank' => 'CIB', 'number' => '100200', 'overdraft' => 50000])
        ->and([$cash->isBank(), $bank->isBank()])->toBe([false, true])
        ->and($cash->account->code)->toBe('1101')
        ->and($this->money->openBank('petty_cash')->overdraft)->toBeNull()
        ->and($this->money->get('main_cash')->is($cash))->toBeTrue()
        ->and($this->money->get($this->books->account('1110'))->is($bank))->toBeTrue()
        ->and($this->money->get($bank)->is($bank))->toBeTrue()
        ->and(AuditEvent::query()->where('event', 'money_account.opened')->first()->payload)->toEqual(['account' => '1101', 'currency' => 'EGP']);
});

it('lists what one entity has, by code', function () {
    Books::open('OTHER')->moneyAccounts()->openCash('main_cash');
    $this->money->openBank('main_bank');
    $this->money->openCash('main_cash');

    $codes = fn (?MoneyAccountKind $kind) => $this->money->all($kind)->map(fn (MoneyAccount $account) => $account->account->code)->all();
    expect($codes(null))->toBe(['1101', '1110'])
        ->and($codes(MoneyAccountKind::Bank))->toBe(['1110'])
        ->and($codes(MoneyAccountKind::Cash))->toBe(['1101']);
});

it('knows what an account holds in its own currency', function () {
    $this->money->openBank('main_bank', 'USD');
    expect((string) $this->money->balance('main_bank'))->toBe((string) usd('0'));

    ($this->fund)(usd('100'), '2027-01-10', 'main_bank');
    ($this->fund)(usd('20'), '2027-02-10', 'main_bank');

    expect($this->money->balance('main_bank')->amount())->toBe('120.00')
        ->and($this->money->balance('main_bank', '2027-01-31')->amount())->toBe('100.00')
        ->and($this->money->balance('main_bank', '2027-01-09')->amount())->toBe('0.00');
});

it('refuses an account that cannot hold money', function (Closure $open, string $exception, string $message) {
    $this->money->openCash('main_cash');

    expect(fn () => $open($this->money, $this->books))->toThrow($exception, $message);
})->with([
    'a group' => [fn ($money, $books) => $money->openCash($books->account('1100')), InvalidMoneyAccount::class, 'group account'],
    'a control account' => [fn ($money) => $money->openCash('accounts_receivable'), InvalidMoneyAccount::class, 'control account'],
    'an expense' => [fn ($money) => $money->openCash('rent_expense'), InvalidMoneyAccount::class, 'not an asset or a liability'],
    'opened before' => [fn ($money) => $money->openBank('main_cash'), InvalidMoneyAccount::class, 'already is one'],
    'overdraft in another currency' => [fn ($money) => $money->openBank('main_bank', overdraft: usd('1')), InvalidMoneyAccount::class, 'must be in EGP'],
    'negative overdraft' => [fn ($money) => $money->openBank('main_bank', overdraft: egp('-1')), InvalidMoneyAccount::class, 'not negative'],
    'of another entity' => [fn ($money) => $money->openCash(Books::open('OTHER')->account('1101')), EntityMismatch::class, 'ACME'],
    'money account of another entity' => [fn ($money) => $money->get(Books::open('OTHER')->moneyAccounts()->openCash('main_cash')), EntityMismatch::class, 'ACME'],
    'never opened' => [fn ($money) => $money->get('main_bank'), InvalidMoneyAccount::class, '1110'],
]);

it('keeps one currency on an account, whoever posts to it', function () {
    ($this->fund)(egp('10'));
    expect(fn () => $this->money->openCash('main_cash', 'USD'))->toThrow(CurrencyMismatch::class, 'already holds EGP');

    $this->books->accounts()->create('1111', 'Dollars', AccountType::Asset, parent: '1100', currency: 'USD');
    expect(fn () => $this->money->openBank($this->books->account('1111')))->toThrow(CurrencyMismatch::class, 'already holds USD');

    $this->money->openCash('main_cash');
    expect(fn () => ($this->fund)(usd('1')))->toThrow(CurrencyMismatch::class, 'only holds EGP')
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and($this->money->openBank($this->books->account('1111'), 'USD')->currency)->toBe('USD');
});

it('accepts a liability account, such as a credit card', function () {
    $this->books->accounts()->create('2301.1', 'Card', AccountType::Liability, parent: '2300');
    $card = $this->money->openBank($this->books->account('2301.1'), overdraft: egp('100'));
    $this->books->journal()->on('2027-01-10')->debit('rent_expense', egp('100'))->credit($card->account, egp('100'))->post();

    expect($this->money->balance($card)->amount())->toBe('-100.00')
        ->and(fn () => $this->books->journal()->on('2027-01-10')->debit('rent_expense', egp('0.01'))->credit($card->account, egp('0.01'))->post())->toThrow(InsufficientFunds::class);
});

it('never lets a cash box hold less than nothing', function () {
    $this->money->openCash('main_cash');
    ($this->fund)(egp('100'));
    ($this->spend)(egp('100'));

    expect(fn () => ($this->spend)(egp('0.01')))->toThrow(InsufficientFunds::class, 'would hold -0.01 EGP on 2027-01-10')
        ->and($this->money->balance('main_cash')->isZero())->toBeTrue();
});

it('looks at every day after the money was taken', function () {
    $this->money->openCash('main_cash');
    ($this->fund)(egp('100'), '2027-01-10');
    ($this->spend)(egp('80'), '2027-01-20');
    ($this->fund)(egp('500'), '2027-02-01');

    // Enough on the day itself and in the end, but not on the 20th.
    expect(fn () => ($this->spend)(egp('50'), '2027-01-15'))->toThrow(InsufficientFunds::class, 'would hold -30.00 EGP on 2027-01-20')
        // Enough in the end, but there was nothing yet.
        ->and(fn () => ($this->spend)(egp('50'), '2027-01-09'))->toThrow(InsufficientFunds::class, '-50.00 EGP on 2027-01-09');

    ($this->spend)(egp('20'), '2027-01-15');
    expect($this->money->balance('main_cash')->amount())->toBe('500.00');
});

it('does not take back money that was spent since', function () {
    $this->money->openCash('main_cash');
    $entry = ($this->fund)(egp('100'));
    ($this->spend)(egp('60'));

    expect(fn () => $this->books->reverse($entry))->toThrow(InsufficientFunds::class)
        ->and($entry->fresh()->isReversed())->toBeFalse();
});

it('lets a bank account go as far as its overdraft', function () {
    $this->money->openBank('main_bank', overdraft: egp('100'));
    ($this->spend)(egp('100'), account: 'main_bank');
    expect(fn () => ($this->spend)(egp('1'), account: 'main_bank'))->toThrow(InsufficientFunds::class);

    $this->money->limitOverdraft('main_bank', null);
    ($this->spend)(egp('1000'), account: 'main_bank');

    $this->money->limitOverdraft('main_bank', egp('500'));
    expect(fn () => ($this->spend)(egp('1'), account: 'main_bank'))->toThrow(InsufficientFunds::class)
        ->and(fn () => $this->money->limitOverdraft('main_bank', usd('1')))->toThrow(InvalidMoneyAccount::class)
        ->and(AuditEvent::query()->where('event', 'money_account.limited')->pluck('payload')->all())->toBe([['overdraft' => null], ['overdraft' => (string) egp('500')]]);

    // Money may always come in, even when that is not enough yet.
    ($this->fund)(egp('1'), account: 'main_bank');
    expect($this->money->balance('main_bank')->amount())->toBe('-1099.00');
});

it('watches payments and refunds as well', function () {
    $this->money->openCash('main_cash');
    $supplier = Customer::query()->create(['name' => 'Ali']);

    expect(fn () => $this->books->payments()->pay($supplier, egp('5'))->on('2027-01-10')->through('main_cash')->post())->toThrow(InsufficientFunds::class);
});

it('forgets an account that nothing uses', function () {
    $this->money->openCash('main_cash');
    $this->money->openBank('main_bank');
    ($this->fund)(egp('10'));
    $this->money->remove('main_cash');
    ($this->spend)(egp('50'));

    expect(fn () => $this->money->get('main_cash'))->toThrow(InvalidMoneyAccount::class)
        ->and(AuditEvent::query()->where('event', 'money_account.removed')->sole()->payload)->toBe(['account' => '1101']);
});

it('protects the settings an account was opened with', function (array $change) {
    $this->money->openCash('main_cash');

    expect(fn () => $this->books->accounts()->update('1101', $change))->toThrow(AccountInUse::class, 'cash box');
})->with([
    'control' => [['is_control' => true]],
    'group' => [['is_group' => true]],
    'type' => [['type' => AccountType::Liability, 'parent_id' => null]],
    'currency' => [['currency' => 'USD']],
]);

it('allows every other change of the account', function () {
    $this->books->accounts()->create('1199', 'Till', AccountType::Asset, parent: '1100');
    $this->money->openCash($this->books->account('1199'));

    expect(fn () => $this->books->accounts()->delete('1199'))->toThrow(AccountInUse::class, 'cash box');
    expect($this->books->accounts()->update('1199', ['name' => 'Shop', 'currency' => 'EGP'])->currency)->toBe('EGP');

    $this->money->remove($this->books->account('1199'));
    $this->books->accounts()->delete('1199');
    expect($this->books->accounts()->find('1199'))->toBeNull();
});

it('needs the treasury feature, and watches nothing without it', function () {
    $this->money->openCash('main_cash');
    $this->books->features()->disable('cheques');
    $this->books->features()->disable('bank_reconciliation');
    $this->books->features()->disable('expenses');
    $this->books->features()->disable('treasury');

    expect(fn () => $this->money->openBank('main_bank'))->toThrow(FeatureDisabled::class);
    ($this->spend)(egp('5'));
    expect($this->money->balance('main_cash')->amount())->toBe('-5.00')
        ->and(fn () => ($this->fund)(usd('1')))->toThrow(CurrencyMismatch::class);
});
