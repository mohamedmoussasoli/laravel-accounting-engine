<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureInUse;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCheque;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoneyAccount;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPayment;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\ItemSettled;
use MohamedMoussaSoli\Accounting\Exceptions\OverSettlement;
use MohamedMoussaSoli\Accounting\Finance\Cheques\ChequeDirection;
use MohamedMoussaSoli\Accounting\Finance\Cheques\ChequeStatus;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\ChequeEvent;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Finance\PaymentKind;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

beforeEach(function () {
    $this->books = Books::open();
    $this->ali = Customer::query()->create(['name' => 'Ali']);
    $this->steel = Customer::query()->create(['name' => 'Steel Co']);
    $money = $this->books->moneyAccounts();
    $this->bank = $money->openBank('main_bank');
    $money->openCash('main_cash');
    $this->books->accounts()->create('1111', 'Dollars', AccountType::Asset, parent: '1100', monetary: true);
    $this->books->roles()->assign('dollars', '1111');
    $this->dollars = $money->openBank('dollars', 'USD');

    $this->cheques = $this->books->cheques();
    $post = fn (string $debit, string $credit) => fn ($party, $amount, ?string $rate = null) => $this->books->journal()->on('2027-01-05')->allowControlAccounts()
        ->debit($debit, $amount, $party, rate: $rate)->credit($credit, $amount, $party, rate: $rate)->post();
    $this->invoice = $post('accounts_receivable', 'sales_revenue');
    $this->bill = $post('inventory', 'accounts_payable');
    $this->receive = fn (string $amount = '1000', string $number = '501') => $this->cheques->receive($this->ali, egp($amount))->number($number)->bank('CIB')->due('2027-02-01')->on('2027-01-10');
    $this->issue = fn (string $amount = '1000', string $number = '901') => $this->cheques->issue($this->steel, egp($amount))->number($number)->from('main_bank')->due('2027-02-01')->on('2027-01-10');
    $this->balances = fn (string ...$codes) => array_map(fn (string $code) => $this->books->balance($code)->base->amount(), array_combine($codes, $codes));
    $this->open = fn ($party) => $this->books->openItems()->of($party)->map(fn ($item) => $item->openMoney()->amount())->all();
    $this->lastEntry = fn (Cheque $cheque) => $cheque->events()->reorder()->latest('id')->first()->entry;
    $this->path = fn (Cheque $cheque) => $cheque->events()->get()->map(fn (ChequeEvent $event) => $event->status->value.' '.$event->happened_on->format('m-d'))->all();
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

// ---- the golden example of the plan

it('follows a cheque that bounces, all the way to the money', function () {
    $invoice = ($this->invoice)($this->ali, egp('1500'));

    // Received: the customer owes less, and we hold a cheque.
    $cheque = ($this->receive)()->against($invoice)->post();
    expect(($this->balances)('1201', '1210', '1110'))->toBe(['1201' => '500.00', '1210' => '1000.00', '1110' => '0.00'])
        ->and(($this->open)($this->ali))->toBe(['500.00']);

    // At the bank: nothing moves yet.
    $cheque = $this->cheques->deposit($cheque, 'main_bank', '2027-01-31');
    expect(($this->balances)('1201', '1210', '1110'))->toBe(['1201' => '500.00', '1210' => '1000.00', '1110' => '0.00']);

    // Bounced: the customer owes everything again, and the bank charges us.
    $cheque = $this->cheques->bounce($cheque, '2027-02-02', egp('25'));
    expect(($this->balances)('1201', '1210', '1110', '5301'))->toBe(['1201' => '1500.00', '1210' => '0.00', '1110' => '-25.00', '5301' => '25.00'])
        ->and(($this->open)($this->ali))->toBe(['1500.00'])
        ->and($cheque->payment->isVoided())->toBeTrue();

    // The same cheque again, and this time it is paid.
    $again = $this->cheques->receive($this->ali, egp('1000'))->number('501')->bank('CIB')->on('2027-02-10')->against($invoice)->post();
    $again = $this->cheques->deposit($again, 'main_bank', '2027-02-10');
    $again = $this->cheques->collect($again, '2027-02-12', fee: egp('5'));
    expect(($this->balances)('1201', '1210', '1110', '5301'))->toBe(['1201' => '500.00', '1210' => '0.00', '1110' => '970.00', '5301' => '30.00'])
        ->and(($this->open)($this->ali))->toBe(['500.00'])
        ->and(($this->path)($cheque))->toBe(['received 01-10', 'deposited 01-31', 'bounced 02-02'])
        ->and(($this->path)($again))->toBe(['received 02-10', 'deposited 02-10', 'collected 02-12']);
});

// ---- receiving

it('keeps a record of the cheque and of what it pays', function () {
    $host = Invoice::issue();
    $cheque = ($this->receive)()->memo('Second instalment')->source($host)->post()->refresh();

    expect($cheque->only(['direction', 'status', 'number', 'bank', 'base_amount', 'money_account_id', 'endorsement_id']))->toBe([
        'direction' => ChequeDirection::Incoming, 'status' => ChequeStatus::Received, 'number' => '501', 'bank' => 'CIB', 'base_amount' => 100000, 'money_account_id' => null, 'endorsement_id' => null,
    ])
        ->and($cheque->due_on->format('Y-m-d'))->toBe('2027-02-01')
        ->and($cheque->money()->equals(egp('1000')))->toBeTrue()
        ->and($cheque->payment->only(['kind', 'number', 'reference', 'memo']))->toBe(['kind' => PaymentKind::Receipt, 'number' => 'RCT-2027-000001', 'reference' => '501', 'memo' => 'Second instalment'])
        ->and($cheque->payment->source->is($host))->toBeTrue()
        ->and($cheque->events->sole()->entry->is($cheque->payment->entry))->toBeTrue()
        ->and(AuditEvent::query()->where('event', 'cheque.received')->sole()->payload)->toEqual(['number' => '501', 'amount' => (string) egp('1000')])
        // Without a date on it, it is due the day it changed hands.
        ->and($this->cheques->receive($this->ali, egp('1'))->number(' 7 ')->on('2027-01-10')->post()->refresh()->only(['number', 'bank']))->toBe(['number' => '7', 'bank' => null])
        ->and(Cheque::query()->where('number', '7')->sole()->due_on->format('Y-m-d'))->toBe('2027-01-10');
});

it('settles the oldest invoices and holds back what the customer withheld', function () {
    ($this->invoice)($this->ali, egp('300'));
    ($this->invoice)($this->ali, egp('800'));
    ($this->receive)()->settleOldest()->deduct('withholding_receivable', egp('10'), 'Withheld')->post();

    expect(($this->open)($this->ali))->toBe(['90.00'])
        ->and(($this->balances)('1210', '1420'))->toBe(['1210' => '1000.00', '1420' => '10.00']);
});

it('receives and issues refunds by cheque', function () {
    $credit = $this->books->journal()->on('2027-01-05')->allowControlAccounts()->debit('sales_returns', egp('50'))->credit('accounts_receivable', egp('50'), $this->ali)->post();
    $debit = $this->books->journal()->on('2027-01-05')->allowControlAccounts()->debit('accounts_payable', egp('70'), $this->steel)->credit('inventory', egp('70'))->post();

    $out = $this->cheques->refundTo($this->ali, egp('50'))->number('1')->from('main_bank')->on('2027-01-10')->against($credit)->post();
    $in = $this->cheques->refundFrom($this->steel, egp('70'))->number('2')->on('2027-01-10')->against($debit)->post();

    expect([$out->direction, $out->status, $out->payment->kind])->toBe([ChequeDirection::Outgoing, ChequeStatus::Issued, PaymentKind::CustomerRefund])
        ->and([$in->direction, $in->status, $in->payment->kind])->toBe([ChequeDirection::Incoming, ChequeStatus::Received, PaymentKind::SupplierRefund])
        ->and(($this->balances)('1201', '2101', '1210', '2110'))->toBe(['1201' => '0.00', '2101' => '0.00', '1210' => '70.00', '2110' => '50.00']);
});

// ---- collecting

it('cashes a cheque that was never deposited', function () {
    $cheque = $this->cheques->collect(($this->receive)()->post(), '2027-02-01', into: 'main_cash')->refresh();

    expect(($this->balances)('1101', '1210'))->toBe(['1101' => '1000.00', '1210' => '0.00'])
        ->and($cheque->status)->toBe(ChequeStatus::Collected)
        ->and($cheque->moneyAccount->account->code)->toBe('1101')
        ->and(($this->lastEntry)($cheque)->memo)->toBe('Cheque 501 collected')
        ->and(($this->lastEntry)($cheque)->source->is($cheque))->toBeTrue()
        ->and(($this->lastEntry)($cheque)->lines->pluck('reference')->unique()->all())->toBe(['501']);
});

it('may be collected in another account than it was deposited in', function () {
    $cheque = $this->cheques->deposit(($this->receive)()->post(), 'main_bank', '2027-01-31');

    expect($this->cheques->collect($cheque, '2027-02-01', into: 'main_cash')->moneyAccount->account->code)->toBe('1101')
        ->and(($this->balances)('1110'))->toBe(['1110' => '0.00']);
});

it('takes the exchange difference when a dollar cheque is paid', function (string $rate, string $gain, string $loss, string $bank) {
    $invoice = ($this->invoice)($this->ali, usd('100'), '48');
    $cheque = $this->cheques->receive($this->ali, usd('100'))->number('1')->on('2027-01-10')->rate('49')->against($invoice)->post();
    expect($cheque->refresh()->base_amount)->toBe(490000);

    $this->cheques->collect($this->cheques->deposit($cheque, 'dollars', '2027-01-11'), '2027-01-12', fee: usd('1'), rate: $rate);
    expect(($this->balances)('1201', '1210', '1111', '4301', '5310'))->toBe(['1201' => '0.00', '1210' => '0.00', '1111' => $bank, '4301' => $gain, '5310' => $loss])
        ->and($this->books->balance('1210')->in('USD')->isZero())->toBeTrue()
        ->and($this->books->balance('1111')->in('USD')->amount())->toBe('99.00');
})->with([
    'a higher rate' => ['50', '200.00', '0.00', '4950.00'],
    'a lower rate' => ['47', '100.00', '200.00', '4653.00'],
    'the same rate' => ['49', '100.00', '0.00', '4851.00'],
]);

it('uses the stored rate of the day the money moves', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-10');
    $this->books->rates()->set('USD', 'EGP', '52', '2027-01-20');
    $cheque = $this->cheques->issue($this->steel, usd('100'))->number('1')->from('dollars')->on('2027-01-10')->post();
    $this->cheques->clear($cheque, '2027-01-20');

    expect(($this->balances)('2110', '1111', '5310', '4301'))->toBe(['2110' => '0.00', '1111' => '-5200.00', '5310' => '200.00', '4301' => '0.00']);
});

// ---- endorsing

it('pays a supplier with the cheque of a customer', function () {
    $invoice = ($this->invoice)($this->ali, egp('1000'));
    $bill = ($this->bill)($this->steel, egp('1200'));
    $cheque = ($this->receive)()->against($invoice)->post();
    $cheque = $this->cheques->endorse($cheque, $this->steel, '2027-01-15', fn ($payment) => $payment->against($bill)->memo('Endorsed'))->refresh();

    expect(($this->balances)('1201', '1210', '2101'))->toBe(['1201' => '0.00', '1210' => '0.00', '2101' => '200.00'])
        ->and($cheque->status)->toBe(ChequeStatus::Endorsed)
        ->and($cheque->endorsement->only(['kind', 'reference', 'memo']))->toBe(['kind' => PaymentKind::Payment, 'reference' => '501', 'memo' => 'Endorsed'])
        ->and(($this->lastEntry)($cheque)->is($cheque->endorsement->entry))->toBeTrue()
        ->and(fn () => $this->books->payments()->void($cheque->endorsement))->toThrow(InvalidPayment::class, 'cheque [501]')
        ->and(fn () => $this->cheques->deposit($cheque, 'main_bank', '2027-01-20'))->toThrow(InvalidCheque::class, 'is endorsed');

    // It bounces in the hands of the supplier: both debts are back.
    $cheque = $this->cheques->bounce($cheque, '2027-02-02');
    expect(($this->balances)('1201', '1210', '2101'))->toBe(['1201' => '1000.00', '1210' => '0.00', '2101' => '1200.00'])
        ->and(($this->open)($this->ali))->toBe(['1000.00'])
        ->and(($this->open)($this->steel))->toBe(['1200.00'])
        ->and($cheque->endorsement->isVoided())->toBeTrue();
});

it('gives a supplier an advance when it settles nothing', function () {
    $this->cheques->endorse(($this->receive)()->post(), $this->steel, '2027-01-15');

    expect(($this->balances)('1230', '1210'))->toBe(['1230' => '1000.00', '1210' => '0.00']);
});

it('leaves nothing behind when a dollar cheque is passed on', function () {
    $bill = ($this->bill)($this->steel, usd('100'), '47');
    $cheque = $this->cheques->receive($this->ali, usd('100'))->number('1')->on('2027-01-10')->rate('48.335')->post();
    $this->cheques->endorse($cheque, $this->steel, '2027-01-15', fn ($payment) => $payment->against($bill)->rate('99')->through('main_cash')->on('2027-03-01'));

    expect(($this->balances)('1210', '2101', '5310', '1101'))->toBe(['1210' => '0.00', '2101' => '0.00', '5310' => '133.50', '1101' => '0.00'])
        ->and($cheque->refresh()->endorsement->paid_on->format('Y-m-d'))->toBe('2027-01-15');
});

it('changes nothing when the endorsement is refused', function () {
    $bill = ($this->bill)($this->steel, egp('500'));
    $cheque = ($this->receive)()->post();

    expect(fn () => $this->cheques->endorse($cheque, $this->steel, '2027-01-15', fn ($payment) => $payment->against($bill, egp('501'))))->toThrow(OverSettlement::class)
        ->and($cheque->refresh()->status)->toBe(ChequeStatus::Received);
});

// ---- ours

it('pays a supplier with a cheque of ours', function () {
    $bill = ($this->bill)($this->steel, egp('1000'));
    $cheque = ($this->issue)()->against($bill)->post()->refresh();

    expect(($this->balances)('2101', '2110', '1110'))->toBe(['2101' => '0.00', '2110' => '1000.00', '1110' => '0.00'])
        ->and($cheque->only(['direction', 'status']))->toBe(['direction' => ChequeDirection::Outgoing, 'status' => ChequeStatus::Issued])
        ->and($cheque->moneyAccount->is($this->bank))->toBeTrue()
        ->and($cheque->payment->number)->toBe('PMT-2027-000001');

    $cheque = $this->cheques->clear($cheque, '2027-02-03', egp('3'));
    expect(($this->balances)('2110', '1110', '5301'))->toBe(['2110' => '0.00', '1110' => '-1003.00', '5301' => '3.00'])
        ->and($cheque->refresh()->status)->toBe(ChequeStatus::Cleared);
});

it('owes the supplier again when a cheque of ours is not paid', function (string $how, ChequeStatus $status) {
    $bill = ($this->bill)($this->steel, egp('1000'));
    $cheque = $this->cheques->{$how}(($this->issue)()->against($bill)->post(), '2027-02-03');

    expect(($this->balances)('2101', '2110', '1110'))->toBe(['2101' => '1000.00', '2110' => '0.00', '1110' => '0.00'])
        ->and(($this->open)($this->steel))->toBe(['1000.00'])
        ->and($cheque->refresh()->status)->toBe($status)
        ->and(($this->issue)()->against($bill)->on('2027-02-04')->post()->status)->toBe(ChequeStatus::Issued);
})->with([['cancel', ChequeStatus::Cancelled], ['bounce', ChequeStatus::Bounced]]);

// ---- going back

it('gives a cheque back to the customer', function () {
    $invoice = ($this->invoice)($this->ali, egp('1000'));
    $cheque = $this->cheques->giveBack(($this->receive)()->against($invoice)->post(), '2027-01-12');

    expect($cheque->refresh()->status)->toBe(ChequeStatus::Returned)
        ->and(($this->open)($this->ali))->toBe(['1000.00'])
        ->and($cheque->payment->voided_on->format('Y-m-d'))->toBe('2027-01-12');
});

it('takes money back out when a cheque bounces after it was paid', function () {
    $invoice = ($this->invoice)($this->ali, egp('1000'));
    $cheque = $this->cheques->collect($this->cheques->deposit(($this->receive)()->against($invoice)->post(), 'main_bank', '2027-01-31'), '2027-02-01', fee: egp('5'));
    $this->cheques->bounce($cheque, '2027-02-05', egp('20'));

    expect(($this->balances)('1201', '1210', '1110', '5301'))->toBe(['1201' => '1000.00', '1210' => '0.00', '1110' => '-20.00', '5301' => '20.00'])
        ->and(($this->lastEntry)($cheque)->memo)->toBe('Bounced cheque 501');

    $ours = $this->cheques->clear(($this->issue)()->post(), '2027-02-01');
    $this->cheques->bounce($ours, '2027-02-05');
    expect(($this->balances)('1110', '2110', '1230'))->toBe(['1110' => '-20.00', '2110' => '0.00', '1230' => '0.00']);
});

it('puts a cheque back in hand from wherever it went', function (string $step) {
    $bill = ($this->bill)($this->steel, egp('1000'));
    $before = ($this->balances)('1110', '1210', '2101');
    $cheque = ($this->receive)()->post();
    $cheque = match ($step) {
        'deposited' => $this->cheques->deposit($cheque, 'main_bank', '2027-01-12'),
        'collected' => $this->cheques->collect($cheque, '2027-01-12', 'main_bank', egp('5')),
        'endorsed' => $this->cheques->endorse($cheque, $this->steel, '2027-01-12', fn ($payment) => $payment->against($bill)),
    };
    expect($cheque->status->value)->toBe($step);

    $cheque = $this->cheques->reopen($cheque, '2027-01-14')->refresh();
    expect(($this->balances)('1110', '1210', '2101'))->toBe(array_replace($before, ['1210' => '1000.00']))
        ->and($cheque->only(['status', 'money_account_id', 'endorsement_id']))->toBe(['status' => ChequeStatus::Received, 'money_account_id' => null, 'endorsement_id' => null])
        ->and(($this->path)($cheque))->toBe(['received 01-10', "{$step} 01-12", 'received 01-14'])
        ->and(($this->open)($this->steel))->toBe(['1000.00'])
        // It is as good as new.
        ->and($this->cheques->collect($cheque, '2027-01-15', 'main_bank')->status)->toBe(ChequeStatus::Collected)
        ->and(($this->balances)('1110', '1210'))->toBe(['1110' => '1000.00', '1210' => '0.00']);
})->with(['deposited', 'collected', 'endorsed']);

it('puts a cheque of ours back among the unpaid ones', function () {
    $cheque = $this->cheques->reopen($this->cheques->clear(($this->issue)()->post(), '2027-01-12'), '2027-01-12')->refresh();

    expect($cheque->status)->toBe(ChequeStatus::Issued)
        ->and($cheque->moneyAccount->is($this->bank))->toBeTrue()
        ->and(($this->balances)('1110', '2110'))->toBe(['1110' => '0.00', '2110' => '1000.00'])
        ->and($this->cheques->clear($cheque, '2027-01-13')->status)->toBe(ChequeStatus::Cleared);
});

// ---- lists

it('lists the cheques whose money still has to move', function () {
    $late = ($this->receive)(number: '1')->due('2027-03-01')->post();
    $early = $this->cheques->deposit(($this->receive)(number: '2')->due('2027-02-01')->post(), 'main_bank', '2027-01-12');
    $ours = ($this->issue)(number: '3')->due('2027-02-15')->post();
    $this->cheques->collect(($this->receive)(number: '4')->post(), '2027-01-12', 'main_cash');
    $other = Books::open('OTHER');
    $other->cheques()->receive($this->ali, egp('1'))->number('9')->on('2027-01-10')->post();

    $ids = fn (...$filter) => $this->cheques->open(...$filter)->modelKeys();
    expect($ids())->toBe([$early->id, $ours->id, $late->id])
        ->and($ids(ChequeDirection::Incoming))->toBe([$early->id, $late->id])
        ->and($ids(ChequeDirection::Outgoing))->toBe([$ours->id])
        ->and($ids(null, '2027-02-15'))->toBe([$early->id, $ours->id])
        ->and($ids(ChequeDirection::Incoming, '2027-01-31'))->toBe([]);
});

// ---- mistakes

it('refuses a step that does not fit where the cheque is', function (string $step, array $allowed) {
    $act = [
        'deposit' => fn (Cheque $cheque) => $this->cheques->deposit($cheque, 'main_bank', '2027-01-20'),
        'collect' => fn (Cheque $cheque) => $this->cheques->collect($cheque, '2027-01-20', 'main_bank'),
        'endorse' => fn (Cheque $cheque) => $this->cheques->endorse($cheque, $this->steel, '2027-01-20'),
        'giveBack' => fn (Cheque $cheque) => $this->cheques->giveBack($cheque, '2027-01-20'),
        'clear' => fn (Cheque $cheque) => $this->cheques->clear($cheque, '2027-01-20'),
        'cancel' => fn (Cheque $cheque) => $this->cheques->cancel($cheque, '2027-01-20'),
        'bounce' => fn (Cheque $cheque) => $this->cheques->bounce($cheque, '2027-01-20'),
        'reopen' => fn (Cheque $cheque) => $this->cheques->reopen($cheque, '2027-01-20'),
    ][$step];

    foreach (ChequeStatus::cases() as $index => $status) {
        $isOurs = in_array($status, [ChequeStatus::Issued, ChequeStatus::Cleared, ChequeStatus::Cancelled], true);
        $cheque = $isOurs ? ($this->issue)(number: "{$index}")->post() : ($this->receive)(number: "{$index}")->post();
        $cheque = match ($status) {
            ChequeStatus::Received, ChequeStatus::Issued => $cheque,
            ChequeStatus::Deposited => $this->cheques->deposit($cheque, 'main_bank', '2027-01-11'),
            ChequeStatus::Collected => $this->cheques->collect($cheque, '2027-01-11', 'main_bank'),
            ChequeStatus::Endorsed => $this->cheques->endorse($cheque, $this->steel, '2027-01-11'),
            ChequeStatus::Returned => $this->cheques->giveBack($cheque, '2027-01-11'),
            ChequeStatus::Cleared => $this->cheques->clear($cheque, '2027-01-11'),
            ChequeStatus::Cancelled => $this->cheques->cancel($cheque, '2027-01-11'),
            ChequeStatus::Bounced => $this->cheques->bounce($cheque, '2027-01-11'),
        };

        in_array($status->value, $allowed, true)
            ? expect($act($cheque)->status)->not->toBe($status)
            : expect(fn () => $act($cheque))->toThrow(InvalidCheque::class, "is {$status->value}");
    }
})->with([
    ['deposit', ['received']],
    ['collect', ['received', 'deposited']],
    ['endorse', ['received']],
    ['giveBack', ['received']],
    ['clear', ['issued']],
    ['cancel', ['issued']],
    ['bounce', ['received', 'deposited', 'collected', 'endorsed', 'issued', 'cleared']],
    ['reopen', ['deposited', 'collected', 'endorsed', 'cleared']],
]);

it('refuses a cheque that cannot be right', function (Closure $make, string $exception, string $message) {
    expect(fn () => $make($this))->toThrow($exception, $message)
        ->and(Cheque::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0);
})->with([
    'no number' => [fn ($test) => $test->cheques->receive($test->ali, egp('1'))->on('2027-01-10')->post(), InvalidCheque::class, 'number'],
    'a blank number' => [fn ($test) => ($test->receive)(number: ' ')->post(), InvalidCheque::class, 'number'],
    'no date' => [fn ($test) => $test->cheques->receive($test->ali, egp('1'))->number('1')->post(), InvalidPayment::class, 'date'],
    'nothing' => [fn ($test) => ($test->receive)('0')->post(), InvalidPayment::class, 'above zero'],
    'ours, on no account' => [fn ($test) => $test->cheques->issue($test->steel, egp('1'))->number('1')->on('2027-01-10')->post(), InvalidCheque::class, 'drawn on'],
    'ours, on a cash box' => [fn ($test) => ($test->issue)()->from('main_cash')->post(), InvalidCheque::class, 'bank account'],
    'ours, in another currency' => [fn ($test) => ($test->issue)()->from('dollars')->post(), CurrencyMismatch::class, 'holds USD, not EGP'],
    'theirs, on our account' => [fn ($test) => ($test->receive)()->from('main_bank')->post(), InvalidCheque::class, 'deposited'],
]);

it('refuses a step that cannot be right', function (Closure $act, string $exception, string $message) {
    $cheque = ($this->receive)()->post();

    expect(fn () => $act($this, $cheque))->toThrow($exception, $message)
        ->and($cheque->refresh()->status)->toBe(ChequeStatus::Received)
        ->and(($this->balances)('1210', '1110'))->toBe(['1210' => '1000.00', '1110' => '0.00']);
})->with([
    'deposited in a cash box' => [fn ($test, $cheque) => $test->cheques->deposit($cheque, 'main_cash', '2027-01-12'), InvalidCheque::class, 'bank account'],
    'deposited in dollars' => [fn ($test, $cheque) => $test->cheques->deposit($cheque, 'dollars', '2027-01-12'), CurrencyMismatch::class, 'USD'],
    'deposited nowhere we know' => [fn ($test, $cheque) => $test->cheques->deposit($cheque, 'petty_cash', '2027-01-12'), InvalidMoneyAccount::class, '1102'],
    'before it was received' => [fn ($test, $cheque) => $test->cheques->deposit($cheque, 'main_bank', '2027-01-09'), InvalidCheque::class, 'on 2027-01-10, after 2027-01-09'],
    'collected nowhere' => [fn ($test, $cheque) => $test->cheques->collect($cheque, '2027-01-12'), InvalidCheque::class, 'say which account'],
    'collected in dollars' => [fn ($test, $cheque) => $test->cheques->collect($cheque, '2027-01-12', 'dollars'), CurrencyMismatch::class, 'USD'],
    'charged nothing' => [fn ($test, $cheque) => $test->cheques->collect($cheque, '2027-01-12', 'main_bank', egp('0')), InvalidCheque::class, 'above zero'],
    'charged in dollars' => [fn ($test, $cheque) => $test->cheques->collect($cheque, '2027-01-12', 'main_bank', usd('1')), InvalidCheque::class, 'in EGP'],
    'bounced with a charge to no account' => [fn ($test, $cheque) => $test->cheques->bounce($cheque, '2027-01-12', egp('5')), InvalidCheque::class, 'say which account'],
    'of another entity' => [fn ($test, $cheque) => Books::open('OTHER')->cheques()->deposit($cheque, 'main_bank', '2027-01-12'), EntityMismatch::class, 'OTHER'],
]);

it('refuses the same cheque while it is still good', function () {
    ($this->receive)()->post();
    expect(fn () => ($this->receive)()->bank(' cib ')->post())->toThrow(InvalidCheque::class, '[501] was already entered')
        ->and(($this->receive)()->bank('NBE')->post()->status)->toBe(ChequeStatus::Received)
        ->and($this->cheques->receive($this->steel, egp('1'))->number('501')->bank('CIB')->on('2027-01-10')->post()->status)->toBe(ChequeStatus::Received)
        ->and(Payment::query()->count())->toBe(3);

    // Ours are told apart by the account and the number, whoever gets them.
    ($this->issue)()->post();
    expect(fn () => $this->cheques->issue($this->ali, egp('5'))->number('901')->from('main_bank')->on('2027-01-10')->post())->toThrow(InvalidCheque::class, '[901]')
        ->and($this->cheques->issue($this->ali, usd('5'))->number('901')->from('dollars')->rate('50')->on('2027-01-10')->post()->status)->toBe(ChequeStatus::Issued);
});

it('is not undone behind its back', function () {
    $invoice = ($this->invoice)($this->ali, egp('1000'));
    $cheque = ($this->receive)()->against($invoice)->post();
    $advance = ($this->receive)(number: '502')->post();

    expect(fn () => $this->books->payments()->void($cheque->payment))->toThrow(InvalidPayment::class, 'cheque [501]')
        ->and(fn () => $this->books->reverse($cheque->payment->entry))->toThrow(ItemSettled::class)
        ->and(fn () => $this->books->reverse($advance->payment->entry))->toThrow(InvalidReversal::class, 'RCT-2027-000002');

    $paid = $this->cheques->collect($cheque, '2027-01-12', 'main_bank');
    expect(fn () => $this->books->reverse(($this->lastEntry)($paid)))->toThrow(InvalidReversal::class, '501');
});

// ---- retries and the feature

it('enters a cheque once for one key', function () {
    $receive = fn (?Closure $change = null) => with(($this->receive)()->idempotencyKey('k'), $change)->post();
    $first = $receive();
    $this->cheques->deposit($first, 'main_bank', '2027-01-12');

    expect($receive()->is($first))->toBeTrue()
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and(fn () => $receive(fn ($cheque) => $cheque->number('502')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $receive(fn ($cheque) => $cheque->bank('NBE')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $receive(fn ($cheque) => $cheque->due('2027-02-02')))->toThrow(IdempotencyConflict::class)
        ->and(fn () => $receive(fn ($cheque) => $cheque->settleOldest()))->toThrow(IdempotencyConflict::class);

    $issue = fn (string $from) => ($this->issue)()->from($from)->idempotencyKey('o')->post();
    $this->books->moneyAccounts()->openBank('petty_cash');
    $ours = $issue('main_bank');
    expect($issue('main_bank')->is($ours))->toBeTrue()
        ->and(fn () => $issue('petty_cash'))->toThrow(IdempotencyConflict::class);

    // A plain payment to the same account is not a cheque.
    $this->books->payments()->receive($this->ali, egp('1000'))->on('2027-01-10')->through('notes_receivable')->idempotencyKey('plain')->post();
    expect(fn () => ($this->receive)(number: '9')->idempotencyKey('plain')->post())->toThrow(IdempotencyConflict::class);
});

it('cannot be switched off while cheques are open', function () {
    $cheque = ($this->receive)()->post();
    expect(fn () => $this->books->features()->disable('cheques'))->toThrow(FeatureInUse::class, 'waiting to be paid');

    $cheque = $this->cheques->collect($cheque, '2027-01-12', 'main_bank');
    $this->books->features()->disable('cheques');

    expect(fn () => ($this->receive)(number: '2')->post())->toThrow(FeatureDisabled::class)
        ->and(Payment::query()->count())->toBe(1)
        ->and($this->cheques->bounce($cheque, '2027-01-13')->status)->toBe(ChequeStatus::Bounced)
        ->and(Books::open('OTHER')->features()->enabled('cheques'))->toBeTrue();
});

it('keeps an account that cheques use', function () {
    ($this->issue)()->post();

    expect(fn () => $this->books->moneyAccounts()->remove('main_bank'))->toThrow(InvalidMoneyAccount::class, 'cheques');
});
