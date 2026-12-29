<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InsufficientFunds;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCustody;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntry;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoneyAccount;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\ItemSettled;
use MohamedMoussaSoli\Accounting\Exceptions\OverSettlement;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\CustodySettlement;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

beforeEach(function () {
    $this->books = Books::open();
    $this->mona = Customer::query()->create(['name' => 'Mona']);
    $this->books->journal()->on('2027-01-02')->debit('main_cash', egp('10000'))->credit('capital', egp('10000'))->post();
    $this->cash = $this->books->moneyAccounts()->openCash('main_cash');
    $this->bank = $this->books->moneyAccounts()->openBank('main_bank');
    $this->custodies = $this->books->custodies();
    $this->give = fn (string $amount = '500') => $this->custodies->give($this->mona, egp($amount))->from('main_cash')->on('2027-01-10');
    $this->balances = fn (string ...$codes) => array_map(fn (string $code) => $this->books->balance($code)->base->amount(), array_combine($codes, $codes));
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

it('follows a custody from the cash box to the last receipt', function () {
    $custody = ($this->give)()->due('2027-01-31')->post();
    expect(($this->balances)('1101', '1220'))->toBe(['1101' => '9500.00', '1220' => '500.00'])
        ->and($this->custodies->outstanding($custody)->amount())->toBe('500.00');

    $first = $this->custodies->settle($custody)->on('2027-01-12')->spend('freight_expense', egp('200'), 'Truck')->spend('vat_input', egp('28'))->post();
    expect(($this->balances)('1220', '5230', '1410'))->toBe(['1220' => '272.00', '5230' => '200.00', '1410' => '28.00'])
        ->and($this->custodies->outstanding($custody)->amount())->toBe('272.00');

    $second = $this->custodies->settle($custody)->on('2027-01-15')->spend('general_expense', egp('200'))->returning(egp('72'))->post();
    expect(($this->balances)('1101', '1220', '5250'))->toBe(['1101' => '9572.00', '1220' => '0.00', '5250' => '200.00'])
        ->and($this->custodies->outstanding($custody)->isZero())->toBeTrue()
        ->and($first->refresh()->only(['number', 'spent', 'returned', 'reimbursed']))->toBe(['number' => 'CSS-2027-000001', 'spent' => 22800, 'returned' => 0, 'reimbursed' => 0])
        ->and($second->refresh()->only(['number', 'spent', 'returned', 'reimbursed']))->toBe(['number' => 'CSS-2027-000002', 'spent' => 20000, 'returned' => 7200, 'reimbursed' => 0])
        ->and($custody->settlements->modelKeys())->toBe([$first->id, $second->id])
        ->and($first->custody->is($custody))->toBeTrue();
});

it('keeps a record of who got what', function () {
    $host = Invoice::issue();
    $custody = ($this->give)()->reference('REQ-1')->source($host)->post()->refresh();
    $line = $custody->entry->lines()->whereNotNull('party_type')->sole();
    $settlement = $this->custodies->settle($custody)->on('2027-01-12')->spend('rent_expense', egp('1'), 'Kiosk')->reference('R-5')->source($host)->memo('Kiosk rent')->post()->refresh();

    expect($custody->number)->toBe('CST-2027-000001')
        ->and($custody->party->is($this->mona))->toBeTrue()
        ->and($custody->money()->equals(egp('500')))->toBeTrue()
        ->and($custody->moneyAccount->is($this->cash))->toBeTrue()
        ->and([$custody->given_on->format('Y-m-d'), $custody->due_on->format('Y-m-d')])->toBe(['2027-01-10', '2027-01-10'])
        ->and($custody->source->is($host))->toBeTrue()
        ->and($custody->entry->memo)->toBe('CST-2027-000001 (REQ-1)')
        ->and($custody->entry->source->is($custody))->toBeTrue()
        ->and($line->party->is($this->mona))->toBeTrue()
        ->and($line->reference)->toBe('REQ-1')
        ->and($custody->entry->lines->pluck('reference')->all())->toBe(['REQ-1', 'REQ-1'])
        ->and($settlement->settled_on->format('Y-m-d'))->toBe('2027-01-12')
        ->and($settlement->source->is($host))->toBeTrue()
        ->and($settlement->entry->memo)->toBe('Kiosk rent')
        ->and($settlement->entry->source->is($settlement))->toBeTrue()
        ->and($settlement->entry->lines->pluck('reference')->all())->toBe(['REQ-1', 'R-5'])
        ->and($settlement->entry->lines->pluck('description')->all())->toBe([null, 'Kiosk'])
        ->and(AuditEvent::query()->where('event', 'custody.given')->sole()->payload)->toEqual(['number' => 'CST-2027-000001', 'amount' => (string) egp('500')])
        ->and(AuditEvent::query()->where('event', 'custody.settled')->sole()->payload)->toEqual(['number' => 'CSS-2027-000001', 'amount' => (string) egp('1')]);

    // Without a reference its number is what people see on the statement.
    expect(($this->give)()->due('2027-02-01')->post()->entry->lines->first()->only(['reference', 'due_on']))->toEqual(['reference' => 'CST-2027-000002', 'due_on' => LedgerDate::parse('2027-02-01')]);
});

it('pays back what an employee spent on top', function () {
    $custody = ($this->give)()->post();
    $spend = fn () => $this->custodies->settle($custody)->on('2027-01-12')->spend('general_expense', egp('530'));
    expect(fn () => $spend()->post())->toThrow(OverSettlement::class, 'Only 500.00 EGP is left');

    $settlement = $spend()->reimburse()->through('main_bank')->post();
    expect(($this->balances)('1220', '5250', '1110', '1101'))->toBe(['1220' => '0.00', '5250' => '530.00', '1110' => '-30.00', '1101' => '9500.00'])
        ->and($settlement->refresh()->only(['spent', 'returned', 'reimbursed']))->toBe(['spent' => 53000, 'returned' => 0, 'reimbursed' => 3000])
        ->and(fn () => $spend()->reimburse()->post())->toThrow(OverSettlement::class, 'Only 0.00 EGP');
});

it('reimburses nothing when there was enough', function () {
    $settlement = $this->custodies->settle(($this->give)()->post())->on('2027-01-12')->spend('general_expense', egp('500'))->reimburse()->post();

    expect($settlement->reimbursed)->toBe(0)->and(($this->balances)('1101'))->toBe(['1101' => '9500.00']);
});

it('returns money to another account than it came from', function () {
    $this->custodies->settle(($this->give)()->post())->on('2027-01-12')->returning(egp('500'))->through($this->bank)->post();

    expect(($this->balances)('1101', '1110', '1220'))->toBe(['1101' => '9500.00', '1110' => '500.00', '1220' => '0.00']);
});

it('deducts an advance from a salary, and pays a supplier from a custody', function () {
    $supplier = Customer::query()->create(['name' => 'Steel Co']);
    $bill = $this->books->journal()->on('2027-01-05')->allowControlAccounts()->debit('inventory', egp('300'))->credit('accounts_payable', egp('300'), $supplier)->post();
    $custody = ($this->give)()->post();
    $settlement = $this->custodies->settle($custody)->on('2027-01-31')->spend('salaries_payable', egp('200'))->spend('accounts_payable', egp('300'), party: $supplier)->post();

    $items = $this->books->openItems();
    $items->settle($items->behind($bill)->sole(), $items->of($supplier)->last());
    expect(($this->balances)('2140', '2101', '1220'))->toBe(['2140' => '-200.00', '2101' => '0.00', '1220' => '0.00']);

    // Voiding it opens the bill of the supplier again.
    $this->custodies->voidSettlement($settlement);
    expect($items->of($supplier)->sole()->openMoney()->amount())->toBe('300.00')
        ->and($this->custodies->outstanding($custody)->amount())->toBe('500.00');
});

it('charges what was spent to a cost center', function () {
    $this->books->dimensions()->create('branch', 'Branch');
    $this->books->dimensions()->addValue('branch', 'CAIRO', 'Cairo');
    $this->custodies->settle(($this->give)()->post())->on('2027-01-12')->spend('general_expense', egp('5'), dimensions: ['branch' => 'CAIRO'])->post();

    expect(JournalLine::query()->whereHas('dimensions')->sole()->debit)->toBe(500);
});

it('keeps dollars at what they were worth when they were given', function () {
    $this->books->accounts()->create('1111', 'Dollars', AccountType::Asset, parent: '1100');
    $dollars = $this->books->moneyAccounts()->openBank($this->books->account('1111'), 'USD');
    $custody = $this->custodies->give($this->mona, usd('100'))->from($dollars)->on('2027-01-10')->rate('50')->post();
    expect(($this->balances)('1111', '1220'))->toBe(['1111' => '-5000.00', '1220' => '5000.00']);

    $this->custodies->settle($custody)->on('2027-01-12')->spend('marketing_expense', usd('33.33'))->spend('general_expense', usd('6.67'))->post();
    expect(($this->balances)('5240', '5250', '1220'))->toBe(['5240' => '1666.50', '5250' => '333.50', '1220' => '3000.00']);

    // 60 are left at 50, and 10 more are bought today at 52.
    $this->custodies->settle($custody)->on('2027-01-15')->spend('rent_expense', usd('70'))->reimburse()->rate('52')->post();
    expect(($this->balances)('5210', '1220', '1111', '4301', '5310'))->toBe(['5210' => '3520.00', '1220' => '0.00', '1111' => '-5520.00', '4301' => '0.00', '5310' => '0.00'])
        ->and($this->books->balance('1220')->in('USD')->isZero())->toBeTrue()
        ->and($this->books->balance('1111')->in('USD')->amount())->toBe('-110.00');
});

it('lists what employees still hold', function () {
    $samir = Customer::query()->create(['name' => 'Samir']);
    $late = ($this->give)('1')->due('2027-03-01')->post();
    $early = ($this->give)('2')->due('2027-02-01')->post();
    $his = $this->custodies->give($samir, egp('3'))->from('main_cash')->on('2027-01-10')->due('2027-02-15')->post();
    $this->custodies->settle(($this->give)('4')->post())->on('2027-01-10')->returning(egp('4'))->post();
    $this->custodies->void(($this->give)('5')->post());
    $other = Books::open('OTHER');
    $other->moneyAccounts()->openBank('main_bank');
    $other->custodies()->give($this->mona, egp('9'))->from('main_bank')->on('2027-01-10')->post();

    expect($this->custodies->open()->modelKeys())->toBe([$early->id, $his->id, $late->id])
        ->and($this->custodies->open($samir)->modelKeys())->toBe([$his->id])
        ->and($this->custodies->open($this->mona)->modelKeys())->toBe([$early->id, $late->id]);
});

// ---- undoing

it('takes back a settlement and then the custody', function () {
    $custody = ($this->give)()->post();
    $settlement = $this->custodies->settle($custody)->on('2027-01-12')->spend('general_expense', egp('450'))->returning(egp('50'))->post();
    expect(fn () => $this->custodies->void($custody))->toThrow(InvalidCustody::class, 'has settlements');

    $void = $this->custodies->voidSettlement($settlement)->refresh();
    expect(($this->balances)('1101', '1220', '5250'))->toBe(['1101' => '9500.00', '1220' => '500.00', '5250' => '0.00'])
        ->and($void->voided_on->format('Y-m-d'))->toBe('2027-01-12')
        ->and($void->entry->reversal->memo)->toBe('Void of CSS-2027-000001')
        ->and(fn () => $this->custodies->voidSettlement($settlement))->toThrow(InvalidCustody::class, 'already void');

    $void = $this->custodies->void($custody, '2027-01-20')->refresh();
    expect(($this->balances)('1101', '1220'))->toBe(['1101' => '10000.00', '1220' => '0.00'])
        ->and($void->voided_on->format('Y-m-d'))->toBe('2027-01-20')
        ->and($this->custodies->outstanding($custody)->isZero())->toBeTrue()
        ->and(fn () => $this->custodies->void($custody))->toThrow(InvalidCustody::class, 'is void')
        ->and(fn () => $this->custodies->settle($custody)->on('2027-01-21')->returning(egp('1'))->post())->toThrow(InvalidCustody::class, 'is void')
        ->and(AuditEvent::query()->whereIn('event', ['custody.voided', 'custody.settlement_voided'])->orderBy('id')->pluck('payload', 'event')->all())
        ->toBe(['custody.settlement_voided' => ['number' => 'CSS-2027-000001'], 'custody.voided' => ['number' => 'CST-2027-000001']]);
});

it('is not undone too early or behind its back', function () {
    $custody = ($this->give)()->post();
    $settlement = $this->custodies->settle($custody)->on('2027-01-12')->returning(egp('50'))->post();

    expect(fn () => $this->custodies->voidSettlement($settlement, '2027-01-11'))->toThrow(InvalidCustody::class, 'before 2027-01-12')
        ->and(fn () => $this->books->reverse($settlement->entry))->toThrow(ItemSettled::class)
        ->and(fn () => $this->books->reverse($custody->entry))->toThrow(ItemSettled::class);

    $this->custodies->voidSettlement($settlement);
    expect(fn () => $this->books->reverse($custody->entry))->toThrow(InvalidReversal::class, 'CST-2027-000001');
});

// ---- mistakes

it('refuses a custody that cannot be right', function (Closure $give, string $exception, string $message) {
    expect(fn () => $give($this)->post())->toThrow($exception, $message)
        ->and(Custody::query()->count())->toBe(0);
})->with([
    'nothing' => [fn ($test) => ($test->give)('0'), InvalidCustody::class, 'above zero'],
    'to nobody' => [fn ($test) => $test->custodies->give(new Customer, egp('1'))->from('main_cash')->on('2027-01-10'), InvalidCustody::class, 'saved first'],
    'due before it is given' => [fn ($test) => ($test->give)()->due('2027-01-09'), InvalidCustody::class, 'due before'],
    'in another currency' => [fn ($test) => $test->custodies->give($test->mona, usd('1'))->from('main_cash')->on('2027-01-10'), CurrencyMismatch::class, 'holds EGP, not USD'],
    'more than there is' => [fn ($test) => ($test->give)('10000.01'), InsufficientFunds::class, '-0.01'],
    'from nowhere' => [fn ($test) => $test->custodies->give($test->mona, egp('1'))->on('2027-01-10'), InvalidCustody::class, 'to come from'],
    'without a date' => [fn ($test) => $test->custodies->give($test->mona, egp('1'))->from('main_cash'), InvalidEntry::class, 'date'],
    'from an account that holds no money' => [fn ($test) => ($test->give)()->from('petty_cash'), InvalidMoneyAccount::class, '1102'],
]);

it('refuses a settlement that cannot be right', function (Closure $change, string $exception, string $message) {
    $custody = ($this->give)()->post();

    expect(fn () => $change($this->custodies->settle($custody)->on('2027-01-12'))->post())->toThrow($exception, $message)
        ->and(CustodySettlement::query()->count())->toBe(0)
        ->and($this->custodies->outstanding($custody)->amount())->toBe('500.00');
})->with([
    'nothing' => [fn ($settlement) => $settlement, InvalidCustody::class, 'spent or returned'],
    'a receipt of zero' => [fn ($settlement) => $settlement->spend('rent_expense', egp('0')), InvalidCustody::class, 'above zero'],
    'less than nothing returned' => [fn ($settlement) => $settlement->spend('rent_expense', egp('5'))->returning(egp('-5')), InvalidCustody::class, 'above zero'],
    'another currency' => [fn ($settlement) => $settlement->spend('rent_expense', usd('1')), CurrencyMismatch::class, 'in EGP, not USD'],
    'returned in another currency' => [fn ($settlement) => $settlement->returning(usd('1')), CurrencyMismatch::class, 'in EGP, not USD'],
    'before it was given' => [fn ($settlement) => $settlement->on('2027-01-09')->returning(egp('1')), InvalidCustody::class, 'only given on 2027-01-10'],
    'more returned than was given' => [fn ($settlement) => $settlement->returning(egp('501'))->reimburse(), OverSettlement::class, '500.00'],
    'spent on top and yet returned' => [fn ($settlement) => $settlement->spend('rent_expense', egp('500'))->returning(egp('1'))->reimburse(), OverSettlement::class, '500.00'],
]);

it('refuses an account in another currency, and another entity', function () {
    $custody = ($this->give)()->post();
    $this->books->moneyAccounts()->openBank('petty_cash', 'USD');
    $other = Books::open('OTHER')->custodies();

    expect(fn () => $this->custodies->settle($custody)->on('2027-01-12')->returning(egp('1'))->through('petty_cash')->post())->toThrow(CurrencyMismatch::class, 'holds USD')
        ->and(fn () => $other->void($custody))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->outstanding($custody))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->settle($custody)->on('2027-01-12')->returning(egp('1'))->post())->toThrow(EntityMismatch::class);
});

// ---- retries and the feature

it('gives and settles once for one key', function () {
    $give = fn (?Closure $change = null) => with(($this->give)()->idempotencyKey('k'), $change)->post();
    $custody = $give();
    expect($give()->is($custody))->toBeTrue()
        ->and(fn () => $give(fn ($custody) => $custody->due('2027-02-01')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $give(fn ($custody) => $custody->from('main_bank')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $give(fn ($custody) => $custody->on('2027-01-11')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $give(fn ($custody) => $custody->rate('1')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => ($this->give)('501')->idempotencyKey('k')->post())->toThrow(IdempotencyConflict::class)
        ->and(fn () => $this->custodies->give(Customer::query()->create(['name' => 'Samir']), egp('500'))->from('main_cash')->on('2027-01-10')->idempotencyKey('k')->post())->toThrow(IdempotencyConflict::class);

    $settle = fn (?Closure $change = null, ?Custody $of = null, string $account = 'rent_expense', string $amount = '5', array $dimensions = [], ?Customer $party = null) => with($this->custodies->settle($of ?? $custody)
        ->spend($account, egp($amount), dimensions: $dimensions, party: $party)->on('2027-01-12')->idempotencyKey('s'), $change)->post();
    $settlement = $settle();
    $other = ($this->give)()->post();
    expect($settle()->is($settlement))->toBeTrue()
        ->and(JournalEntry::query()->count())->toBe(4)
        ->and(fn () => $settle(fn ($settlement) => $settlement->returning(egp('1'))))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(fn ($settlement) => $settlement->reimburse()))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(fn ($settlement) => $settlement->through('main_bank')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(fn ($settlement) => $settlement->rate('1')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(fn ($settlement) => $settlement->on('2027-01-13')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(of: $other))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(account: 'general_expense'))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(amount: '6'))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(dimensions: ['a' => 'b']))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $settle(party: $this->mona))->toThrow(IdempotencyConflict::class);
});

it('cannot be switched off while employees hold money', function () {
    $custody = ($this->give)()->post();
    expect(fn () => $this->books->features()->disable('expenses'))->toThrow(FeatureInUse::class, 'still hold money');

    $settlement = $this->custodies->settle($custody)->on('2027-01-12')->returning(egp('500'))->post();
    $this->books->features()->disable('expenses');

    expect(fn () => ($this->give)()->post())->toThrow(FeatureDisabled::class)
        ->and($this->custodies->voidSettlement($settlement)->isVoided())->toBeTrue()
        ->and(Books::open('OTHER')->features()->enabled('expenses'))->toBeTrue();
});

it('keeps an account that custodies use', function () {
    ($this->give)()->post();

    expect(fn () => $this->books->moneyAccounts()->remove('main_cash'))->toThrow(InvalidMoneyAccount::class, 'custodies');
});
