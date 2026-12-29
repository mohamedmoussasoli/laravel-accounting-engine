<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InsufficientFunds;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntry;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoneyAccount;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidTransfer;
use MohamedMoussaSoli\Accounting\Finance\Models\Transfer;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

beforeEach(function () {
    $this->books = Books::open();
    $money = $this->books->moneyAccounts();
    $open = function (string $code, string $name, string $currency) use ($money) {
        $this->books->accounts()->create($code, $name, AccountType::Asset, parent: '1100', monetary: true);
        $this->books->roles()->assign($name, $code);

        return $money->openBank($name, $currency);
    };

    $this->cash = $money->openCash('main_cash');
    $this->bank = $money->openBank('main_bank');
    $this->dollars = $open('1111', 'dollars', 'USD');
    $this->moreDollars = $open('1112', 'more_dollars', 'USD');
    $this->euros = $open('1113', 'euros', 'EUR');
    $this->books->journal()->on('2027-01-02')->debit('main_cash', egp('100000'))->credit('capital', egp('100000'))->post();
    $this->books->journal()->on('2027-01-02')->debit('dollars', usd('1000'), rate: '48')->credit('capital', usd('1000'), rate: '48')->post();

    $this->transfers = $this->books->transfers();
    $this->balances = fn (string ...$codes) => array_map(fn (string $code) => $this->books->balance($code)->base->amount(), array_combine($codes, $codes));
    $this->held = fn (string $role) => $money->balance($role)->amount();
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

it('moves cash to the bank', function () {
    $host = Invoice::issue();
    $transfer = $this->transfers->send(egp('1000'))->from('main_cash')->to($this->books->account('1110'))->on('2027-01-10')->reference('SLIP-7')->source($host)->post()->refresh();

    expect(($this->held)('main_cash'))->toBe('99000.00')->and(($this->held)('main_bank'))->toBe('1000.00')
        ->and($transfer->number)->toBe('TRF-2027-000001')
        ->and($transfer->sentMoney()->equals(egp('1000')))->toBeTrue()
        ->and($transfer->receivedMoney()->equals(egp('1000')))->toBeTrue()
        ->and($transfer->base_amount)->toBe(100000)
        ->and($transfer->sent_on->format('Y-m-d'))->toBe('2027-01-10')
        ->and($transfer->arrived_on->format('Y-m-d'))->toBe('2027-01-10')
        ->and($transfer->arrivalEntry)->toBeNull()
        ->and($transfer->source->is($host))->toBeTrue()
        ->and($transfer->entry->memo)->toBe('TRF-2027-000001 (SLIP-7)')
        ->and($transfer->entry->source->is($transfer))->toBeTrue()
        ->and($transfer->entry->lines->pluck('reference')->unique()->all())->toBe(['SLIP-7'])
        ->and(AuditEvent::query()->where('event', 'transfer.sent')->sole()->payload)->toEqual(['number' => 'TRF-2027-000001', 'amount' => (string) egp('1000')])
        ->and($this->transfers->send(egp('1'))->from('main_cash')->to('main_bank')->on('2027-01-10')->memo('Float')->post()->entry->memo)->toBe('Float');
});

it('pays a fee on top, on a line of its own', function () {
    $transfer = $this->transfers->send(egp('1000'))->from('main_cash')->to('main_bank')->on('2027-01-10')->fee(egp('12.50'))->post();

    expect(($this->balances)('1101', '1110', '5301'))->toBe(['1101' => '98987.50', '1110' => '1000.00', '5301' => '12.50'])
        ->and($transfer->fee)->toBe(1250)
        ->and($transfer->entry->lines->where('account_id', $this->cash->account_id)->pluck('credit')->all())->toBe([100000, 1250]);

    $this->books->dimensions()->create('branch', 'Branch');
    $this->books->dimensions()->addValue('branch', 'CAIRO', 'Cairo');
    $other = $this->transfers->send(egp('1'))->from('main_cash')->to('main_bank')->on('2027-01-10')->fee(egp('2'), 'general_expense', ['branch' => 'CAIRO'])->post();
    expect(($this->balances)('5250'))->toBe(['5250' => '2.00'])
        ->and(JournalLine::query()->where('entry_id', $other->entry_id)->whereHas('dimensions')->sole()->debit)->toBe(200);
});

it('takes what is missing as a bank charge when no currency is exchanged', function () {
    $transfer = $this->transfers->send(egp('1000'))->from('main_cash')->to('main_bank')->on('2027-01-10')->receiving(egp('990'))->post();

    expect(($this->balances)('1101', '1110', '5301'))->toBe(['1101' => '99000.00', '1110' => '990.00', '5301' => '10.00'])
        ->and($transfer->receivedMoney()->amount())->toBe('990.00');
});

// ---- between currencies

it('sells dollars for more or less than the rate of the day', function (string $received, string $gain, string $loss) {
    $this->transfers->send(usd('100'))->from('dollars')->to('main_bank')->on('2027-01-10')->rate('50')->receiving(egp($received))->post();

    expect(($this->balances)('1111', '1110', '4301', '5310'))->toBe(['1111' => '43000.00', '1110' => $received, '4301' => $gain, '5310' => $loss])
        ->and(($this->held)('dollars'))->toBe('900.00');
})->with([
    'more' => ['5010.00', '10.00', '0.00'],
    'less' => ['4990.00', '0.00', '10.00'],
    'the same' => ['5000.00', '0.00', '0.00'],
]);

it('buys dollars, and values them at the rate of the day', function () {
    $this->transfers->send(egp('5050'))->from('main_cash')->to('dollars')->on('2027-01-10')->rate('50')->receiving(usd('100'))->post();

    expect(($this->balances)('1101', '1111', '5310'))->toBe(['1101' => '94950.00', '1111' => '53000.00', '5310' => '50.00'])
        ->and(($this->held)('dollars'))->toBe('1100.00');
});

it('works out what arrives from the rates, without a gain or a loss', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-10');
    $this->books->rates()->set('EUR', 'EGP', '55', '2027-01-10');
    $send = fn ($amount, string $from, string $to, ?string $rate = null) => $this->transfers->send($amount)->from($from)->to($to)->on('2027-01-10')->rate($rate)->post()->receivedMoney()->amount();

    expect($send(usd('100'), 'dollars', 'main_bank'))->toBe('5000.00')
        ->and($send(usd('100'), 'dollars', 'main_bank', '51'))->toBe('5100.00')
        ->and($send(egp('5100'), 'main_bank', 'dollars', '51'))->toBe('100.00')
        ->and($send(usd('110'), 'dollars', 'euros'))->toBe('100.00')
        ->and($send(usd('100'), 'dollars', 'euros', '49.5'))->toBe('90.00')
        // 100 / 50.35 = 1.986..., which is worth 100 and not 100.20.
        ->and($send(egp('100'), 'main_cash', 'more_dollars', '50.35'))->toBe('1.99')
        ->and(($this->balances)('1112', '4301', '5310'))->toBe(['1112' => '100.00', '4301' => '0.00', '5310' => '0.00']);
});

it('values two foreign currencies each at its own rate', function () {
    $this->books->rates()->set('EUR', 'EGP', '55', '2027-01-10');
    $this->transfers->send(usd('110'))->from('dollars')->to('euros')->on('2027-01-10')->rate(ExchangeRate::of('USD', 'EGP', '50', '2027-01-10'))->receiving(Money::of('98', 'EUR'))->post();

    expect(($this->balances)('1111', '1113', '5310'))->toBe(['1111' => '42500.00', '1113' => '5390.00', '5310' => '110.00']);
});

it('keeps the value of dollars that only change banks', function () {
    $this->transfers->send(usd('100'))->from('dollars')->to('more_dollars')->on('2027-01-10')->rate('50')->fee(usd('2'))->receiving(usd('97'))->post();

    expect(($this->balances)('1111', '1112', '5301', '4301', '5310'))->toBe(['1111' => '42900.00', '1112' => '4850.00', '5301' => '250.00', '4301' => '0.00', '5310' => '0.00']);
});

// ---- on the way

it('keeps money that is on its way apart until it arrives', function () {
    $transfer = $this->transfers->send(usd('100'))->from('dollars')->to('main_bank')->on('2027-01-10')->rate('50')->fee(usd('1'))->reference('SWIFT')->inTransit()->post();

    expect(($this->balances)('1111', '1190', '1110', '5301'))->toBe(['1111' => '42950.00', '1190' => '5000.00', '1110' => '0.00', '5301' => '50.00'])
        ->and($transfer->refresh()->only(['received', 'arrived_on']))->toBe(['received' => null, 'arrived_on' => null])
        ->and($transfer->receivedMoney())->toBeNull()
        ->and(Transfer::query()->inTransit()->count())->toBe(1);

    $arrived = $this->transfers->arrive($transfer, '2027-01-13', egp('5100'));
    expect(($this->balances)('1190', '1110', '4301'))->toBe(['1190' => '0.00', '1110' => '5100.00', '4301' => '100.00'])
        ->and($this->books->balance('1190')->in('USD')->isZero())->toBeTrue()
        ->and($arrived->refresh()->arrived_on->format('Y-m-d'))->toBe('2027-01-13')
        ->and($arrived->received)->toBe(510000)
        ->and($arrived->arrivalEntry->memo)->toBe('Arrival of TRF-2027-000001')
        ->and($arrived->arrivalEntry->entry_date->format('Y-m-d'))->toBe('2027-01-13')
        ->and($arrived->arrivalEntry->lines->where('account_id', '!=', $this->books->account('4301')->id)->pluck('reference')->unique()->all())->toBe(['SWIFT'])
        ->and(Transfer::query()->inTransit()->count())->toBe(0)
        ->and(AuditEvent::query()->where('event', 'transfer.arrived')->sole()->payload)->toEqual(['number' => 'TRF-2027-000001', 'received' => (string) egp('5100')])
        ->and(fn () => $this->transfers->arrive($transfer, '2027-01-14'))->toThrow(InvalidTransfer::class, 'already arrived');
});

it('brings in what arrives in another way', function () {
    $this->books->rates()->set('USD', 'EGP', '49', '2027-01-13');
    $send = fn ($amount, string $from, string $to, ?string $rate = null) => $this->transfers->send($amount)->from($from)->to($to)->on('2027-01-10')->rate($rate)->inTransit()->post();

    // All of it, at the rate of the day it arrives.
    expect($this->transfers->arrive($send(usd('100'), 'dollars', 'main_bank', '50'), '2027-01-13')->received)->toBe(490000)
        ->and(($this->balances)('5310'))->toBe(['5310' => '100.00'])
        ->and($this->transfers->arrive($send(egp('5000'), 'main_cash', 'dollars'), '2027-01-13', rate: '50')->received)->toBe(10000)
        // In the same currency it keeps the value it left with.
        ->and($this->transfers->arrive($send(usd('10'), 'dollars', 'more_dollars', '50'), '2027-01-13')->received)->toBe(1000)
        ->and(($this->balances)('1112', '1190', '4301', '5310'))->toBe(['1112' => '500.00', '1190' => '0.00', '4301' => '0.00', '5310' => '100.00']);

    $this->transfers->arrive($send(egp('100'), 'main_cash', 'main_bank'), '2027-01-13', egp('95'));
    expect(($this->balances)('5301', '1190'))->toBe(['5301' => '5.00', '1190' => '0.00']);
});

it('refuses an arrival that cannot be right', function (Closure $arrive, string $exception, string $message) {
    $transfer = $this->transfers->send(egp('100'))->from('main_cash')->to('main_bank')->on('2027-01-10')->inTransit()->post();

    expect(fn () => $arrive($this->transfers, $transfer))->toThrow($exception, $message)
        ->and(($this->balances)('1190'))->toBe(['1190' => '100.00']);
})->with([
    'before it left' => [fn ($transfers, $transfer) => $transfers->arrive($transfer, '2027-01-09'), InvalidTransfer::class, '2027-01-10'],
    'more than was sent' => [fn ($transfers, $transfer) => $transfers->arrive($transfer, '2027-01-11', egp('100.01')), InvalidTransfer::class, 'More arrived'],
    'nothing' => [fn ($transfers, $transfer) => $transfers->arrive($transfer, '2027-01-11', egp('0')), InvalidTransfer::class, 'above zero'],
    'another currency' => [fn ($transfers, $transfer) => $transfers->arrive($transfer, '2027-01-11', usd('1')), InvalidTransfer::class, 'in EGP'],
    'a rate for nothing' => [fn ($transfers, $transfer) => $transfers->arrive($transfer, '2027-01-11', rate: '50'), InvalidTransfer::class, 'no rate'],
    'another entity' => [fn ($transfers, $transfer) => Books::open('OTHER')->transfers()->arrive($transfer, '2027-01-11'), EntityMismatch::class, 'OTHER'],
]);

// ---- undoing

it('takes back a transfer in full', function (bool $inTransit) {
    $before = ($this->balances)('1101', '1111', '1190', '5301', '4301', '5310');
    $transfer = $this->transfers->send(egp('5000'))->from('main_cash')->to('dollars')->on('2027-01-10')->rate('50')->fee(egp('5'));
    $transfer = $inTransit ? $this->transfers->arrive($transfer->inTransit()->post(), '2027-01-12', usd('99'), '50') : $transfer->receiving(usd('99'))->post();

    $void = $this->transfers->void($transfer);

    expect(($this->balances)('1101', '1111', '1190', '5301', '4301', '5310'))->toBe($before)
        ->and($void->refresh()->isVoided())->toBeTrue()
        ->and($void->voided_on->format('Y-m-d'))->toBe($inTransit ? '2027-01-12' : '2027-01-10')
        ->and($void->entry->reversal->memo)->toBe('Void of TRF-2027-000001')
        ->and(AuditEvent::query()->where('event', 'transfer.voided')->sole()->payload)->toBe(['number' => 'TRF-2027-000001'])
        ->and(fn () => $this->transfers->void($transfer))->toThrow(InvalidTransfer::class, 'is void');
})->with(['at once' => false, 'after it arrived' => true]);

it('takes back a transfer that never arrived', function () {
    $transfer = $this->transfers->send(egp('100'))->from('main_cash')->to('main_bank')->on('2027-01-10')->inTransit()->post();
    expect(fn () => $this->transfers->void($transfer, '2027-01-09'))->toThrow(InvalidTransfer::class);

    $this->transfers->void($transfer, '2027-01-20');
    expect(($this->balances)('1190', '1101'))->toBe(['1190' => '0.00', '1101' => '100000.00'])
        ->and($transfer->entry->reversal->entry_date->format('Y-m-d'))->toBe('2027-01-20')
        ->and(Transfer::query()->inTransit()->count())->toBe(0)
        ->and(fn () => $this->transfers->arrive($transfer, '2027-01-21'))->toThrow(InvalidTransfer::class, 'is void')
        ->and(fn () => Books::open('OTHER')->transfers()->void($transfer))->toThrow(EntityMismatch::class);
});

it('is not reversed behind its back', function () {
    $transfer = $this->transfers->send(egp('100'))->from('main_cash')->to('main_bank')->on('2027-01-10')->post();

    expect(fn () => $this->books->reverse($transfer->entry))->toThrow(InvalidReversal::class, 'TRF-2027-000001')
        ->and(($this->held)('main_bank'))->toBe('100.00');
});

// ---- mistakes

it('refuses a transfer that cannot be right', function (Closure $change, string $exception, string $message) {
    $transfer = $this->transfers->send(egp('100'))->from('main_cash')->to('main_bank')->on('2027-01-10');

    expect(fn () => $change($transfer, $this->transfers)->post())->toThrow($exception, $message)
        ->and(Transfer::query()->count())->toBe(0);
})->with([
    'to itself' => [fn ($transfer) => $transfer->to('main_cash'), InvalidTransfer::class, 'the same'],
    'more than there is' => [fn ($transfer) => $transfer->fee(egp('99900.01')), InsufficientFunds::class, '-0.01'],
    'nothing' => [fn ($transfer, $transfers) => $transfers->send(egp('0'))->from('main_cash')->to('main_bank')->on('2027-01-10'), InvalidTransfer::class, 'above zero'],
    'a free fee' => [fn ($transfer) => $transfer->fee(egp('0')), InvalidTransfer::class, 'above zero'],
    'a fee in another currency' => [fn ($transfer) => $transfer->fee(usd('1')), CurrencyMismatch::class, 'in EGP'],
    'another currency than the account' => [fn ($transfer) => $transfer->from('dollars'), CurrencyMismatch::class, 'in USD'],
    'received in another currency' => [fn ($transfer) => $transfer->receiving(usd('1')), InvalidTransfer::class, 'in EGP'],
    'received more' => [fn ($transfer) => $transfer->receiving(egp('101')), InvalidTransfer::class, 'More arrived'],
    'received while on its way' => [fn ($transfer) => $transfer->receiving(egp('99'))->inTransit(), InvalidTransfer::class, 'when it arrives'],
    'a rate for nothing' => [fn ($transfer) => $transfer->rate('50'), InvalidTransfer::class, 'no rate'],
    'no known rate' => [fn ($transfer) => $transfer->to('dollars'), ExchangeRateNotFound::class, 'USD'],
    'an account that holds no money' => [fn ($transfer) => $transfer->to('petty_cash'), InvalidMoneyAccount::class, '1102'],
    'no source' => [fn ($transfer, $transfers) => $transfers->send(egp('1'))->to('main_bank')->on('2027-01-10'), InvalidTransfer::class, 'take the money from'],
    'no destination' => [fn ($transfer, $transfers) => $transfers->send(egp('1'))->from('main_cash')->on('2027-01-10'), InvalidTransfer::class, 'bring the money to'],
    'no date' => [fn ($transfer, $transfers) => $transfers->send(egp('1'))->from('main_cash')->to('main_bank'), InvalidEntry::class, 'date'],
]);

it('refuses a rate for the base currency', function () {
    $transfer = $this->transfers->send(usd('10'))->from('dollars')->to('main_bank')->on('2027-01-10')->rate('50')->inTransit()->post();

    expect(fn () => $this->transfers->arrive($transfer, '2027-01-11', egp('500'), '50'))->toThrow(InvalidExchangeRate::class, 'EGP needs no rate');
});

// ---- retries and the feature

it('sends once for one key', function () {
    $send = fn (?Closure $change = null) => with($this->transfers->send(egp('100'))->from('main_cash')->to('main_bank')->on('2027-01-10')->reference('A')->idempotencyKey('k'), $change)->post();
    $first = $send();

    expect($send(fn ($transfer) => $transfer->reference('B'))->id)->toBe($first->id)
        ->and(JournalEntry::query()->count())->toBe(3)
        ->and(fn () => $send(fn ($transfer) => $transfer->on('2027-01-11')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $send(fn ($transfer) => $transfer->from('main_bank')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $send(fn ($transfer) => $transfer->to($this->bank)))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $send(fn ($transfer) => $transfer->receiving(egp('99'))))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $send(fn ($transfer) => $transfer->rate('1')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $send(fn ($transfer) => $transfer->rate(ExchangeRate::of('USD', 'EGP', '1', '2027-01-10'))))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $send(fn ($transfer) => $transfer->fee(egp('1'))))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $send(fn ($transfer) => $transfer->inTransit()))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $this->transfers->send(egp('101'))->from('main_cash')->to('main_bank')->on('2027-01-10')->idempotencyKey('k')->post())->toThrow(IdempotencyConflict::class)
        ->and(Books::open('OTHER')->features()->enabled('treasury'))->toBeTrue();
});

it('tells the parts of a fee apart', function () {
    $send = fn (string $amount, string $account, array $dimensions) => $this->transfers->send(egp('100'))->from('main_cash')->to('main_bank')->on('2027-01-10')->idempotencyKey('k')->fee(egp($amount), $account, $dimensions)->post();
    $send('1', 'bank_charges', []);

    foreach ([['2', 'bank_charges', []], ['1', 'general_expense', []], ['1', 'bank_charges', ['branch' => 'A']]] as $fee) {
        expect(fn () => $send(...$fee))->toThrow(IdempotencyConflict::class);
    }
});

it('cannot be switched off while money is on its way', function () {
    foreach (['cheques', 'bank_reconciliation', 'expenses'] as $feature) {
        $this->books->features()->disable($feature);
    }

    Books::open('OTHER')->features()->disable('cheques');
    $transfer = $this->transfers->send(egp('100'))->from('main_cash')->to('main_bank')->on('2027-01-10')->inTransit()->post();
    expect(fn () => $this->books->features()->disable('treasury'))->toThrow(FeatureInUse::class, 'on their way');

    $this->transfers->arrive($transfer, '2027-01-11');
    $this->books->features()->disable('treasury');
    expect(fn () => $this->transfers->send(egp('1'))->from('main_cash')->to('main_bank')->on('2027-01-10')->post())->toThrow(AccountingException::class, 'disabled');

    // What happened before can still be put right.
    $this->transfers->void($transfer);
    expect(($this->balances)('1110', '1190'))->toBe(['1110' => '0.00', '1190' => '0.00']);
});

it('keeps an account that transfers use', function () {
    $this->transfers->send(egp('1'))->from('main_cash')->to('main_bank')->on('2027-01-10')->post();

    expect(fn () => $this->books->moneyAccounts()->remove('main_cash'))->toThrow(InvalidMoneyAccount::class, 'has transfers')
        ->and(fn () => $this->books->moneyAccounts()->remove('main_bank'))->toThrow(InvalidMoneyAccount::class);
});
