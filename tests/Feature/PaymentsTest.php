<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPayment;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidSettlement;
use MohamedMoussaSoli\Accounting\Exceptions\ItemSettled;
use MohamedMoussaSoli\Accounting\Exceptions\OpenItemNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\OverSettlement;
use MohamedMoussaSoli\Accounting\Exceptions\PaymentVoided;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Finance\PaymentKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\Models\Settlement;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;
use MohamedMoussaSoli\Accounting\Tests\Support\Supplier;

beforeEach(function () {
    $this->books = Books::open();
    $this->ali = Customer::query()->create(['name' => 'Ali']);
    $this->payments = $this->books->payments();

    $post = fn (string $debit, string $credit) => fn ($amount, ?string $rate = null, string $on = '2027-01-10') => $this->books->journal()->on($on)->allowControlAccounts()
        ->debit($debit, $amount, $this->ali, rate: $rate)->credit($credit, $amount, $this->ali, rate: $rate)->post();
    $this->invoice = $post('accounts_receivable', 'sales_revenue');
    $this->creditNote = $post('sales_returns', 'accounts_receivable');
    $this->bill = $post('inventory', 'accounts_payable');
    $this->balances = fn (string ...$codes) => array_map(fn (string $code) => $this->books->balance($code)->base->amount(), array_combine($codes, $codes));
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

// ---- the golden example of the plan

it('collects a dollar invoice at two other rates and ends at zero in both currencies', function () {
    $invoice = ($this->invoice)(usd('1000'), '48');

    $this->payments->receive($this->ali, usd('400'))->on('2027-02-10')->through('main_bank')->rate('51')->against($invoice)->post();
    expect(($this->balances)('1110', '1201', '4301', '5310'))->toBe(['1110' => '20400.00', '1201' => '28800.00', '4301' => '1200.00', '5310' => '0.00']);

    $this->payments->receive($this->ali, usd('600'))->on('2027-03-10')->through('main_bank')->rate('47')->against($invoice)->post();
    expect(($this->balances)('1110', '1201', '4301', '5310'))->toBe(['1110' => '48600.00', '1201' => '0.00', '4301' => '1200.00', '5310' => '600.00'])
        ->and($this->books->balance('1201')->in('USD')->isZero())->toBeTrue()
        ->and($this->books->incomeStatement(null, '2027-12-31')->netProfit->amount())->toBe('48600.00')
        ->and($this->books->openItems()->of($this->ali))->toHaveCount(0)
        ->and(Settlement::query()->whereNotNull('exchange_entry_id')->count())->toBe(0);
});

it('mirrors it for a supplier, where a higher rate is a loss', function () {
    $bill = ($this->bill)(usd('1000'), '48');
    $this->payments->pay($this->ali, usd('400'))->on('2027-02-10')->through('main_bank')->rate('51')->against($bill)->post();
    $this->payments->pay($this->ali, usd('600'))->on('2027-03-10')->through('main_bank')->rate('47')->against($bill)->post();

    expect(($this->balances)('1110', '2101', '4301', '5310'))->toBe(['1110' => '-48600.00', '2101' => '0.00', '4301' => '600.00', '5310' => '1200.00']);
});

// ---- records

it('keeps a numbered record of the payment', function () {
    $host = Invoice::issue();
    $payment = $this->payments->receive($this->ali, egp('10'))->on('2027-01-15')->through($this->books->account('1101'))->reference('TRX-9')->memo('Thanks')->source($host)->post();

    expect($payment->only(['kind', 'number', 'amount', 'settled_amount', 'currency', 'reference', 'memo']))->toBe(['kind' => PaymentKind::Receipt, 'number' => 'RCT-2027-000001', 'amount' => 1000, 'settled_amount' => 1000, 'currency' => 'EGP', 'reference' => 'TRX-9', 'memo' => 'Thanks'])
        ->and($payment->refresh()->party->is($this->ali))->toBeTrue()
        ->and($payment->source->is($host))->toBeTrue()
        ->and($payment->account->code)->toBe('1101')
        ->and($payment->paid_on->format('Y-m-d'))->toBe('2027-01-15')
        ->and($payment->money()->amount())->toBe('10.00')
        ->and($payment->entry->source->is($payment))->toBeTrue()
        ->and($payment->entry->memo)->toBe('Thanks')
        ->and($payment->isVoided())->toBeFalse();

    $second = $this->payments->receive($this->ali, egp('1'))->on('2027-01-15')->through('main_cash')->reference('X')->post();
    expect($second->number)->toBe('RCT-2027-000002')->and($second->entry->memo)->toBe('RCT-2027-000002 (X)')
        ->and($this->payments->pay($this->ali, egp('1'))->on('2027-01-15')->through('main_cash')->post()->number)->toBe('PMT-2027-000001');
});

// ---- allocation

it('spreads one payment over invoices at different rates', function () {
    $first = ($this->invoice)(usd('100'), '48');
    $second = ($this->invoice)(usd('100'), '52');

    $this->payments->receive($this->ali, usd('150'))->on('2027-02-10')->through('main_bank')->rate('50')->against($second, usd('100'))->against($first)->post();

    // 100 @ 52 loses 200, 50 @ 48 gains 100.
    expect(($this->balances)('1201', '4301', '5310'))->toBe(['1201' => '2400.00', '4301' => '100.00', '5310' => '200.00'])
        ->and($this->books->openItems()->of($this->ali)->sole()->openMoney()->amount())->toBe('50.00');
});

it('pays installments in the order they fall due', function () {
    $entry = $this->books->journal()->on('2027-01-10')->allowControlAccounts()
        ->debit('accounts_receivable', egp('50'), $this->ali, dueOn: '2027-03-01')
        ->debit('accounts_receivable', egp('50'), $this->ali, dueOn: '2027-02-01')
        ->credit('sales_revenue', egp('100'))->post();

    $this->payments->receive($this->ali, egp('70'))->on('2027-01-20')->through('main_cash')->against($entry)->post();

    expect($this->books->openItems()->of($this->ali)->sole())->due_on->format('Y-m-d')->toBe('2027-03-01')->open_amount->toBe(3000);
});

it('settles the document of the host application', function () {
    Books::salesRule($this->books);
    $invoice = Invoice::issue();
    $this->books->record($invoice, 'issued');

    $this->payments->receive($invoice->customer, egp('114'))->on('2027-01-20')->through('main_cash')->against($invoice)->post();
    expect($this->books->balance('1201')->base->isZero())->toBeTrue();
});

it('settles the oldest first and keeps the rest as an advance', function () {
    ($this->invoice)(egp('60'), on: '2027-01-12');
    ($this->invoice)(egp('30'), on: '2027-01-05');
    ($this->invoice)(usd('5'), '48');

    $this->payments->receive($this->ali, egp('50'))->on('2027-01-20')->through('main_cash')->settleOldest()->post();
    expect($this->books->openItems()->of($this->ali, currency: 'EGP')->sole()->openMoney()->amount())->toBe('40.00');

    $this->payments->receive($this->ali, egp('50'))->on('2027-01-21')->through('main_cash')->settleOldest()->post();
    expect(($this->balances)('1201', '2120'))->toBe(['1201' => '240.00', '2120' => '10.00'])
        ->and($this->books->openItems()->of($this->ali, currency: 'EGP')->sole()->account->code)->toBe('2120');
});

it('combines chosen invoices with the oldest', function () {
    ($this->invoice)(egp('10'), on: '2027-01-05');
    $chosen = ($this->invoice)(egp('10'), on: '2027-01-12');
    $this->payments->receive($this->ali, egp('15'))->on('2027-01-20')->through('main_cash')->against($chosen)->settleOldest()->post();

    expect($this->books->openItems()->of($this->ali)->sole())->posted_on->format('Y-m-d')->toBe('2027-01-05')->open_amount->toBe(500);
});

it('keeps an advance until an invoice comes', function () {
    $payment = $this->payments->receive($this->ali, usd('100'))->on('2027-01-05')->through('main_bank')->rate('50')->post();
    $invoice = ($this->invoice)(usd('100'), '48');

    $this->books->openItems()->settle($this->books->openItems()->behind($payment)[0], $this->books->openItems()->behind($invoice)[0]);
    expect(($this->balances)('2120', '1201', '4301'))->toBe(['2120' => '0.00', '1201' => '0.00', '4301' => '200.00']);
});

it('records a payment dated before the invoice it settles', function () {
    $invoice = ($this->invoice)(egp('10'), on: '2027-01-12');
    $this->payments->receive($this->ali, egp('10'))->on('2027-01-02')->through('main_cash')->against($invoice)->post();

    expect(Settlement::query()->sole()->settled_on->format('Y-m-d'))->toBe('2027-01-12');
});

// ---- deductions

it('settles more than what reached the bank', function () {
    $invoice = ($this->invoice)(usd('100'), '48');
    $payment = $this->payments->receive($this->ali, usd('97'))->on('2027-02-10')->through('main_bank')->rate('50')->against($invoice)
        ->deduct('bank_charges', usd('2'), 'Wire fee')->deduct($this->books->account('1420'), usd('1'))->post();

    expect(($this->balances)('1110', '5301', '1420', '1201', '4301'))->toBe(['1110' => '4850.00', '5301' => '100.00', '1420' => '50.00', '1201' => '0.00', '4301' => '200.00'])
        ->and($payment->settled_amount)->toBe(10000)
        ->and($payment->entry->lines()->pluck('description')->filter()->all())->toContain('Wire fee');
});

it('withholds tax from a supplier', function () {
    $bill = ($this->bill)(egp('1000'));
    $this->payments->pay($this->ali, egp('990'))->on('2027-02-10')->through('main_bank')->against($bill)->deduct('withholding_payable', egp('10'))->post();

    expect(($this->balances)('1110', '2210', '2101'))->toBe(['1110' => '-990.00', '2210' => '10.00', '2101' => '0.00']);
});

// ---- across currencies

it('pays a dollar invoice in pounds and in euros', function () {
    $invoice = ($this->invoice)(usd('100'), '48');

    $this->payments->receive($this->ali, egp('2550'))->on('2027-02-10')->through('main_cash')->against($invoice, usd('50'), paying: egp('2550'))->post();
    expect(($this->balances)('1101', '1201', '4301'))->toBe(['1101' => '2550.00', '1201' => '2400.00', '4301' => '150.00']);

    $eur = Money::of('45', 'EUR');
    $this->payments->receive($this->ali, $eur)->on('2027-02-11')->through('main_bank')->rate('52')->against($invoice, usd('50'), paying: $eur)->post();
    expect(($this->balances)('1110', '1201', '5310'))->toBe(['1110' => '2340.00', '1201' => '0.00', '5310' => '60.00'])
        ->and($this->books->balance('1201')->in('USD')->isZero())->toBeTrue();
});

it('finds the rate between the two currencies when nobody agreed on one', function () {
    $invoice = ($this->invoice)(usd('100'), '48');
    $pay = fn () => $this->payments->receive($this->ali, egp('6000'))->on('2027-02-10')->through('main_cash')->against($invoice)->post();
    expect($pay)->toThrow(ExchangeRateNotFound::class);

    $this->books->rates()->set('USD', 'EGP', '50', '2027-02-10');
    $pay();
    expect(($this->balances)('1201', '4301', '2120'))->toBe(['1201' => '0.00', '4301' => '200.00', '2120' => '1000.00']);
});

it('works in a base currency without decimals and with three', function (string $base) {
    $books = Books::open('NEW', $base);
    $sale = $books->journal()->on('2027-01-10')->allowControlAccounts()->debit('accounts_receivable', usd('10'), $this->ali, rate: '0.30715')->credit('sales_revenue', usd('10'), rate: '0.30715')->post();

    foreach (['3.33', '3.33', '3.34'] as $index => $amount) {
        $books->payments()->receive($this->ali, usd($amount))->on('2027-02-10')->through('main_bank')->rate("0.31{$index}7")->against($sale)->post();
    }

    expect($books->balance('1201')->base->isZero())->toBeTrue()->and($books->verifier()->problems())->toBe([]);
})->with(['JPY', 'KWD']);

// ---- refunds

it('refunds a customer and is refunded by a supplier', function () {
    $credit = ($this->creditNote)(usd('10'), '48');
    $this->payments->refundTo($this->ali, usd('10'))->on('2027-02-10')->through('main_bank')->rate('50')->against($credit)->post();
    expect(($this->balances)('1110', '1201', '5310'))->toBe(['1110' => '-500.00', '1201' => '0.00', '5310' => '20.00']);

    $advance = $this->payments->pay($this->ali, usd('10'))->on('2027-02-10')->through('main_bank')->rate('50')->post();
    expect($this->books->balance('1230')->base->amount())->toBe('500.00');
    $refund = $this->payments->refundFrom($this->ali, usd('10'))->on('2027-02-11')->through('main_bank')->rate('49')->against($advance)->post();
    expect($refund->number)->toBe('SRF-2027-000001')->and($this->books->balance('1230')->base->isZero())->toBeTrue()->and($this->books->balance('5310')->base->amount())->toBe('30.00');
});

it('does not refund more than there is', function () {
    $credit = ($this->creditNote)(egp('10'));
    expect(fn () => $this->payments->refundTo($this->ali, egp('11'))->on('2027-02-10')->through('main_cash')->against($credit)->post())->toThrow(InvalidPayment::class, '1.00 EGP is left')
        ->and(Payment::query()->count())->toBe(0);
});

// ---- void

it('voids a returned payment and opens the invoices again', function () {
    $one = ($this->invoice)(usd('100'), '48');
    $two = ($this->invoice)(usd('50'), '49');
    $payment = $this->payments->receive($this->ali, usd('170'))->on('2027-02-10')->through('main_bank')->rate('50')->against($one)->against($two)->post();
    $before = ($this->balances)('1201');

    // The advance that was left is used up before the cheque comes back.
    $third = ($this->invoice)(usd('20'), '47', '2027-02-15');
    $advance = $this->books->openItems()->of($this->ali, account: $this->books->account('2120'))->sole();
    $this->books->openItems()->settle($advance, $this->books->openItems()->behind($third)[0]);

    $voided = $this->payments->void($payment, '2027-02-20');

    expect($voided->voided_on->format('Y-m-d'))->toBe('2027-02-20')
        ->and(($this->balances)('1110', '1201', '2120', '4301', '5310'))->toBe(['1110' => '0.00', '1201' => '8190.00', '2120' => '0.00', '4301' => '0.00', '5310' => '0.00'])
        ->and($this->books->openItems()->of($this->ali))->toHaveCount(3)
        ->and($before)->toBe(['1201' => '0.00'])
        ->and(fn () => $this->payments->void($payment))->toThrow(PaymentVoided::class);
});

it('voids on the day of the payment, or today once that month is closed', function () {
    $this->travelTo('2027-03-03');
    $pay = fn () => $this->payments->receive($this->ali, egp('10'))->on('2027-02-10')->through('main_cash')->post();
    [$one, $two] = [$pay(), $pay()];

    expect($this->payments->void($one)->voided_on->format('Y-m-d'))->toBe('2027-02-10');
    $this->books->periods()->close($this->books->periods()->on('2027-02-10'));
    expect($this->payments->void($two)->voided_on->format('Y-m-d'))->toBe('2027-03-03');
});

it('cannot be reversed behind its back', function () {
    $invoice = ($this->invoice)(egp('10'));
    $payment = $this->payments->receive($this->ali, egp('10'))->on('2027-02-10')->through('main_cash')->against($invoice)->post();

    expect(fn () => $this->books->reverse($payment->entry))->toThrow(ItemSettled::class)
        ->and(fn () => Books::open('OTHER')->payments()->void($payment))->toThrow(EntityMismatch::class);
});

// ---- retries

it('posts once for one key', function () {
    $invoice = ($this->invoice)(egp('10'));
    $pay = fn (string $amount) => $this->payments->receive($this->ali, egp($amount))->on('2027-02-10')->through('main_cash')->against($invoice)->idempotencyKey('k')->post();
    $first = $pay('10');

    $this->books->features()->disable('payments');
    expect($pay('10')->id)->toBe($first->id)
        ->and(fn () => $pay('11'))->toThrow(IdempotencyConflict::class)
        ->and(JournalEntry::query()->count())->toBe(2);
});

it('tells different requests apart', function (Closure $change) {
    $request = fn (Closure $change) => $change($this->payments->receive($this->ali, egp('10'))->on('2027-02-10')->through('main_cash')->idempotencyKey('k'))->post();
    $request(fn ($payment) => $payment);
    expect(fn () => $request($change))->toThrow(IdempotencyConflict::class);
})->with([
    [fn ($payment) => $payment->on('2027-02-11')],
    [fn ($payment) => $payment->through('main_bank')],
    [fn ($payment) => $payment->rate('1')],
    [fn ($payment) => $payment->settleOldest()],
    [fn ($payment) => $payment->deduct('bank_charges', egp('1'))],
    [fn ($payment) => $payment->against(new Customer(['id' => 5]))],
]);

it('tells every part of what it settles and deducts apart', function (Closure $change) {
    $invoice = ($this->invoice)(usd('100'), '48');
    $other = ($this->invoice)(usd('100'), '48');
    $request = fn (?Closure $change = null) => ($change ?? fn ($payment) => $payment->against($invoice, usd('10'), egp('500'))->deduct('bank_charges', egp('5')))(
        $this->payments->receive($this->ali, egp('495'))->on('2027-02-10')->through('main_cash')->idempotencyKey('k'), $invoice, $other,
    )->post();
    $first = $request();

    expect($request()->id)->toBe($first->id)->and(fn () => $request($change))->toThrow(IdempotencyConflict::class);
})->with([
    'target' => [fn ($payment, $invoice, $other) => $payment->against($other, usd('10'), egp('500'))->deduct('bank_charges', egp('5'))],
    'amount' => [fn ($payment, $invoice) => $payment->against($invoice, usd('11'), egp('500'))->deduct('bank_charges', egp('5'))],
    'paying' => [fn ($payment, $invoice) => $payment->against($invoice, usd('10'), egp('499'))->deduct('bank_charges', egp('5'))],
    'account of the deduction' => [fn ($payment, $invoice) => $payment->against($invoice, usd('10'), egp('500'))->deduct('sales_discounts', egp('5'))],
    'amount of the deduction' => [fn ($payment, $invoice) => $payment->against($invoice, usd('10'), egp('500'))->deduct('bank_charges', egp('6'))],
    'dimensions of the deduction' => [fn ($payment, $invoice) => $payment->against($invoice, usd('10'), egp('500'))->deduct('bank_charges', egp('5'), dimensions: ['branch' => 'CAI'])],
]);

it('tells the kind, the party and the amount apart', function (Closure $other) {
    $this->payments->receive($this->ali, egp('10'))->on('2027-02-10')->through('main_cash')->idempotencyKey('k')->post();
    expect(fn () => $other->bindTo($this)()->on('2027-02-10')->through('main_cash')->idempotencyKey('k')->post())->toThrow(IdempotencyConflict::class);
})->with([
    'kind' => [fn () => $this->payments->pay($this->ali, egp('10'))],
    'party' => [fn () => $this->payments->receive(Customer::query()->create(['name' => 'Mona']), egp('10'))],
    'kind of party' => [fn () => $this->payments->receive(Supplier::query()->findOrFail($this->ali->id), egp('10'))],
    'currency' => [fn () => $this->payments->receive($this->ali, usd('10'))],
]);

it('keeps the keys of two entities apart', function () {
    $pay = fn ($books, string $amount) => $books->payments()->receive($this->ali, egp($amount))->on('2027-02-10')->through('main_cash')->idempotencyKey('k')->post();
    expect($pay($this->books, '10')->amount)->toBe(1000)->and($pay(Books::open('OTHER'), '20')->amount)->toBe(2000);
});

it('writes down who posted and voided what', function () {
    $payment = $this->payments->receive($this->ali, usd('10'))->on('2027-02-10')->through('main_bank')->rate('50')->reference('CHQ-7')->post();
    $lines = $payment->entry->lines()->get();
    $this->payments->void($payment);
    $event = fn (string $event) => AuditEvent::query()->where('event', $event)->sole();

    expect($event('payment.posted')->only(['entity_id', 'subject_id', 'payload']))->toEqual(['entity_id' => $this->books->entity->id, 'subject_id' => $payment->id, 'payload' => ['number' => 'RCT-2027-000001', 'amount' => '10.00 USD']])
        ->and($event('payment.voided')->payload)->toBe(['number' => 'RCT-2027-000001'])
        ->and($lines->pluck('reference')->unique()->all())->toBe(['CHQ-7'])
        ->and($payment->entry->reversal->memo)->toBe('Void of RCT-2027-000001');
});

it('uses exactly what is left, and leaves alone what it cannot reach', function () {
    $one = ($this->invoice)(usd('10'), '48', '2027-01-05');
    ($this->invoice)(usd('10'), '48', '2027-01-06');

    $this->payments->receive($this->ali, usd('10'))->on('2027-02-10')->through('main_bank')->rate('48')->against($one, usd('10'))->settleOldest()->post();
    expect($this->books->openItems()->of($this->ali)->sole())->posted_on->format('Y-m-d')->toBe('2027-01-06')->open_amount->toBe(1000)
        ->and(Settlement::query()->count())->toBe(1)
        ->and($this->books->balance('2120')->base->isZero())->toBeTrue();
});

it('says what is wrong with each currency', function () {
    expect(fn () => $this->payments->receive($this->ali, egp('5'))->on('2027-02-01')->through('main_cash')->deduct('bank_charges', egp('0'))->post())->toThrow(InvalidPayment::class, 'above zero, [0.00 EGP]')
        ->and(fn () => $this->payments->receive($this->ali, egp('0.01'))->on('2027-02-01')->through('main_cash')->rate('1')->against(($this->invoice)(usd('1'), '48'), usd('0.01'), egp('0.02'))->post())->toThrow(OverSettlement::class, 'only 0.01 EGP left, but 0.02 EGP');
});

// ---- refusals

it('refuses what makes no sense', function (Closure $payment, string $exception, string $message = '') {
    ($this->invoice)(usd('10'), '48');
    $payment = $payment->bindTo($this)($this->payments);

    expect(fn () => $payment->post())->toThrow($exception, $message)
        ->and(Payment::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBeLessThanOrEqual(2);
})->with([
    'no date' => [fn ($payments) => $payments->receive($this->ali, egp('1'))->through('main_cash'), InvalidPayment::class, 'needs a date'],
    'no account' => [fn ($payments) => $payments->receive($this->ali, egp('1'))->on('2027-02-01'), InvalidPayment::class, 'cash or bank'],
    'zero' => [fn ($payments) => $payments->receive($this->ali, egp('0'))->on('2027-02-01')->through('main_cash'), InvalidPayment::class, 'above zero'],
    'negative deduction' => [fn ($payments) => $payments->receive($this->ali, egp('1'))->on('2027-02-01')->through('main_cash')->deduct('bank_charges', egp('-1')), InvalidPayment::class, 'above zero'],
    'deduction in another currency' => [fn ($payments) => $payments->receive($this->ali, egp('1'))->on('2027-02-01')->through('main_cash')->deduct('bank_charges', usd('1')), CurrencyMismatch::class],
    'unsaved party' => [fn ($payments) => $payments->receive(new Customer, egp('1'))->on('2027-02-01')->through('main_cash'), InvalidPayment::class, 'saved first'],
    'nothing open' => [fn ($payments) => $payments->receive($this->ali, egp('1'))->on('2027-02-01')->through('main_cash')->against($this->ali), OpenItemNotFound::class],
    'wrong side' => [fn ($payments) => $payments->pay($this->ali, usd('1'))->on('2027-02-01')->through('main_cash')->rate('48')->against(OpenItem::query()->first()), OpenItemNotFound::class],
    'more than open' => [fn ($payments) => $payments->receive($this->ali, usd('20'))->on('2027-02-01')->through('main_cash')->rate('48')->against(OpenItem::query()->first(), usd('11')), OverSettlement::class, 'Only 10.00 USD is open'],
    'more than paid' => [fn ($payments) => $payments->receive($this->ali, usd('5'))->on('2027-02-01')->through('main_cash')->rate('48')->against(OpenItem::query()->first(), usd('6')), OverSettlement::class, 'only 5.00 USD left'],
    'zero allocation' => [fn ($payments) => $payments->receive($this->ali, usd('5'))->on('2027-02-01')->through('main_cash')->rate('48')->against(OpenItem::query()->first(), usd('0')), InvalidPayment::class, 'allocation must be above zero'],
    'twice' => [fn ($payments) => $payments->receive($this->ali, usd('5'))->on('2027-02-01')->through('main_cash')->rate('48')->against(OpenItem::query()->first(), usd('1'))->against(OpenItem::query()->first(), usd('1')), InvalidPayment::class, 'same item twice'],
    'paying without amount' => [fn ($payments) => $payments->receive($this->ali, egp('5'))->on('2027-02-01')->through('main_cash')->against(OpenItem::query()->first(), paying: egp('5')), InvalidPayment::class, 'together with its amount'],
    'paying in the same currency' => [fn ($payments) => $payments->receive($this->ali, usd('5'))->on('2027-02-01')->through('main_cash')->rate('48')->against(OpenItem::query()->first(), usd('5'), usd('5')), InvalidPayment::class, 'another currency'],
    'paying nothing' => [fn ($payments) => $payments->receive($this->ali, egp('5'))->on('2027-02-01')->through('main_cash')->against(OpenItem::query()->first(), usd('5'), egp('0')), InvalidPayment::class, 'take something'],
    'item of another party' => [fn ($payments) => $payments->receive(Customer::query()->create(['name' => 'Mona']), usd('5'))->on('2027-02-01')->through('main_cash')->rate('48')->against(OpenItem::query()->first()), InvalidPayment::class, 'another party'],
    'unknown role' => [fn ($payments) => $payments->receive($this->ali, egp('1'))->on('2027-02-01')->through('nothing'), AccountingException::class],
]);

it('wants one currency per allocation', function () {
    $entry = $this->books->journal()->on('2027-01-10')->allowControlAccounts()
        ->debit('accounts_receivable', usd('1'), $this->ali, rate: '48')->debit('accounts_receivable', egp('1'), $this->ali)->credit('sales_revenue', egp('49'))->post();

    expect(fn () => $this->payments->receive($this->ali, egp('5'))->on('2027-02-01')->through('main_cash')->against($entry)->post())->toThrow(CurrencyMismatch::class, 'share a currency');
});

it('respects the features', function (string $off, bool $receive, bool $pay) {
    $this->books->features()->disable('payments');
    $this->books->features()->disable($off);
    $off === 'payments' ?: $this->books->features()->enable('payments');

    foreach ([['receive', $receive], ['refundTo', $receive], ['pay', $pay], ['refundFrom', $pay]] as [$method, $allowed]) {
        $act = fn () => $this->payments->{$method}($this->ali, egp('1'))->on('2027-02-01')->through('main_cash')->post();

        $allowed && str_starts_with($method, 'refund')
            ? expect($act)->toThrow(InvalidPayment::class)
            : ($allowed ? expect($act())->toBeInstanceOf(Payment::class) : expect($act)->toThrow(FeatureDisabled::class));
    }
})->with([['payments', false, false], ['receivables', false, true], ['payables', true, false]]);

// ---- random work, checked against the ledger after every step

it('keeps the items equal to the ledger whatever happens', function (int $seed) {
    mt_srand($seed);
    $money = fn () => mt_rand(0, 1) ? usd(mt_rand(1, 90).'.'.mt_rand(10, 99)) : egp(mt_rand(1, 900).'.'.mt_rand(10, 99));
    $rate = fn ($money) => $money->currency->code === 'EGP' ? null : '4'.mt_rand(6, 9).'.'.mt_rand(100, 999);
    $payments = [];

    for ($step = 0; $step < 40; $step++) {
        $on = '2027-02-'.str_pad((string) mt_rand(1, 28), 2, '0', STR_PAD_LEFT);
        $amount = $money();

        try {
            match (mt_rand(0, 6)) {
                0, 1 => ($this->invoice)($amount, $rate($amount), $on),
                2 => ($this->creditNote)($amount, $rate($amount), $on),
                3, 4 => $payments[] = $this->payments->receive($this->ali, $amount)->on($on)->through('main_bank')->rate($rate($amount))->settleOldest()->post(),
                5 => $payments === [] ?: $this->payments->void($payments[array_rand($payments)], '2027-03-01'),
                6 => ($pair = OpenItem::query()->open()->where('side', 'debit')->first()) === null ?: $this->books->openItems()->settle(
                    $pair, OpenItem::query()->open()->where('side', 'credit')->where('currency', $pair->currency)->first() ?? $pair, on: '2027-03-01'),
            };
        } catch (PaymentVoided|InvalidSettlement) {
            // Picked something that is already done.
        }

        $step % 8 === 7 && expect($this->books->verifier()->problems())->toBe([], "seed {$seed}, step {$step}");
    }

    expect($this->books->trialBalance(null, '2027-12-31')->isBalanced())->toBeTrue();
})->with(range(1, 6));

it('accepts a rate as an object, and knows it again', function () {
    $pay = fn (ExchangeRate|string $rate) => $this->payments->receive($this->ali, usd('10'))->on('2027-02-10')->through('main_bank')->rate($rate)->idempotencyKey('k')->post();
    $first = $pay(ExchangeRate::of('USD', 'EGP', '51', '2027-02-10'));

    expect($this->books->balance('1110')->base->amount())->toBe('510.00')->and($pay('51')->id)->toBe($first->id);
});
