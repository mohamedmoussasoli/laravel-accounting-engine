<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\CreditLimitExceeded;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\DocumentVoided;
use MohamedMoussaSoli\Accounting\Exceptions\DuplicateReference;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDocument;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidTax;
use MohamedMoussaSoli\Accounting\Exceptions\ItemSettled;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Finance\DocumentKind;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;
use MohamedMoussaSoli\Accounting\Tests\Support\Supplier;

beforeEach(function () {
    $this->books = Books::open();
    $this->books->taxes()->create('VAT', 'VAT', '14', '2027-01-01');
    $this->documents = $this->books->documents();
    $this->ali = Customer::query()->create(['name' => 'Ali']);
    $this->balances = fn (string|int ...$codes) => array_map(fn (string $code) => $this->books->balance($code)->base->amount(), array_combine($codes = array_map(strval(...), $codes), $codes));
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

it('issues an invoice and posts it', function () {
    $host = Invoice::issue();
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->dueOn('2027-02-10')->memo('January')->source($host)
        ->line('Chairs', '49.995', '3', taxes: ['VAT'])
        ->line('Delivery', '20', account: 'service_revenue')
        ->issue();

    expect($invoice->only(['kind', 'number', 'net', 'tax', 'total', 'currency', 'exchange_rate', 'memo', 'prices_include_tax']))->toBe([
        'kind' => DocumentKind::Invoice, 'number' => 'INV-2027-000001', 'net' => 16999, 'tax' => 2100, 'total' => 19099, 'currency' => 'EGP', 'exchange_rate' => '1', 'memo' => 'January', 'prices_include_tax' => false,
    ])
        ->and(($this->balances)('1201', '4101', '4102', '2201'))->toBe(['1201' => '190.99', '4101' => '149.99', '4102' => '20.00', '2201' => '21.00'])
        ->and($invoice->refresh()->due_on->format('Y-m-d'))->toBe('2027-02-10')
        ->and($invoice->issued_on->format('Y-m-d'))->toBe('2027-01-10')
        ->and($invoice->party->is($this->ali))->toBeTrue()
        ->and($invoice->source->is($host))->toBeTrue()
        ->and($invoice->entry->memo)->toBe('January')
        ->and($invoice->entry->source->is($invoice))->toBeTrue()
        ->and($invoice->lines->map->only(['position', 'description', 'quantity', 'unit_price', 'discount', 'net', 'tax'])->all())->toBe([
            ['position' => 1, 'description' => 'Chairs', 'quantity' => '3', 'unit_price' => '49.995', 'discount' => 0, 'net' => 14999, 'tax' => 2100],
            ['position' => 2, 'description' => 'Delivery', 'quantity' => '1', 'unit_price' => '20', 'discount' => 0, 'net' => 2000, 'tax' => 0],
        ])
        ->and($invoice->taxes->sole()->only(['percent', 'taxable', 'amount', 'is_recoverable']))->toBe(['percent' => '14', 'taxable' => 14999, 'amount' => 2100, 'is_recoverable' => true])
        ->and($invoice->taxes()->first()->tax->code)->toBe('VAT')
        ->and($invoice->netMoney()->amount())->toBe('169.99')
        ->and($invoice->taxMoney()->amount())->toBe('21.00')
        ->and($invoice->totalMoney()->amount())->toBe('190.99')
        ->and($invoice->isVoided())->toBeFalse();
});

it('mirrors the accounts for every kind', function (string $kind, array $expected) {
    $this->documents->{$kind}($this->ali)->on('2027-01-10')->line('A', '100', account: $expected[0], taxes: ['VAT'])->issue();
    expect(($this->balances)(...array_keys($expected[1])))->toBe($expected[1]);
})->with([
    ['invoice', [null, ['1201' => '114.00', '4101' => '100.00', '2201' => '14.00']]],
    ['creditNote', [null, ['1201' => '-114.00', '4190' => '100.00', '2201' => '-14.00']]],
    ['bill', ['inventory', ['2101' => '114.00', '1301' => '100.00', '1410' => '14.00']]],
    ['debitNote', ['inventory', ['2101' => '-114.00', '1301' => '-100.00', '1410' => '-14.00']]],
]);

it('puts a tax that cannot be recovered into the cost', function () {
    $this->books->taxes()->create('SCH', 'Schedule', '10', '2027-01-01', purchaseRole: null, includedInBase: true);
    $bill = $this->documents->bill($this->ali)->on('2027-01-10')
        ->line('A', '100', account: 'inventory', taxes: ['SCH', 'VAT'])->line('B', '50', account: $this->books->account('5250'))->issue();

    expect(($this->balances)('2101', '1301', '5250', '1410'))->toBe(['2101' => '175.40', '1301' => '110.00', '5250' => '50.00', '1410' => '15.40'])
        ->and($bill->taxes->pluck('is_recoverable')->all())->toBe([false, true]);
});

it('gives discounts per line and on the whole', function (bool $inclusive, array $totals) {
    $builder = $this->documents->invoice($this->ali)->on('2027-01-10')->pricesIncludeTax($inclusive)
        ->line('A', '100', '2', discount: '10%', taxes: ['VAT'])
        ->line('B', '50', discount: egp('5'), taxes: ['VAT'])
        ->line('Free', '30', discount: '100%')
        ->discount('10%');

    $preview = $builder->preview();
    expect(Document::query()->count())->toBe(0);
    $invoice = $builder->issue();

    expect([$invoice->net, $invoice->tax, $invoice->total])->toBe($totals)
        ->and([$preview->net->minor, $preview->tax->minor, $preview->total->minor])->toBe($totals)
        ->and($preview->lines[0]->total()->minor)->toBe($inclusive ? 16200 : 18468)
        ->and($invoice->lines->pluck('discount')->all())->toBe([3800, 950, 3000])
        ->and($invoice->entry->lines()->count())->toBe(4);
})->with([
    'before tax' => [false, [20250, 2835, 23085]],
    'with tax' => [true, [17764, 2486, 20250]],
]);

it('spreads a fixed discount to the last piaster', function () {
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '10')->line('B', '10')->line('C', '10')->discount(egp('10'))->issue();
    expect($invoice->lines->pluck('net')->all())->toBe([666, 667, 667]);
});

it('asks for installments and collects them one by one', function () {
    $invoice = $this->documents->invoice($this->ali, 'USD')->on('2027-01-10')->rate('48.01')
        ->installments(['2027-03-10' => 1, '2027-01-10' => 1, '2027-02-10' => 1])->line('A', '100')->issue();
    $items = $this->books->openItems()->behind($invoice);

    expect($items->map(fn ($item) => [$item->due_on->format('Y-m-d'), $item->amount])->all())->toBe([['2027-01-10', 3334], ['2027-02-10', 3333], ['2027-03-10', 3333]])
        ->and($items->sum('base_amount'))->toBe(480100)
        ->and($items[0]->reference)->toBe('INV-2027-000001')
        ->and($invoice->due_on->format('Y-m-d'))->toBe('2027-03-10');

    $this->books->payments()->receive($this->ali, usd('100'))->on('2027-03-01')->through('main_bank')->rate('48.01')->against($invoice)->post();
    expect($this->books->balance('1201')->base->isZero())->toBeTrue();
});

it('works in a foreign currency to the last unit', function (string $base, string $rate) {
    $books = Books::open('NEW', $base);
    $books->taxes()->create('VAT', 'VAT', '14', '2027-01-01');
    $books->taxes()->create('EXT', 'Extra', '0.5', '2027-01-01');
    $builder = $books->documents()->invoice($this->ali, 'USD')->on('2027-01-10')->rate($rate);

    foreach (['0.33', '17.77', '0.01', '1234.56'] as $price) {
        $builder->line('A', $price, taxes: ['VAT', 'EXT']);
    }

    $invoice = $builder->issue();
    $value = ExchangeRate::of('USD', $base, $rate, '2027-01-10')->convert($invoice->totalMoney());

    expect($books->balance('1201')->base->amount())->toBe($value->amount())
        ->and($books->balance('5320')->base->isZero())->toBeTrue()
        ->and($books->trialBalance(null, '2027-12-31')->isBalanced())->toBeTrue()
        ->and($books->taxReport('2027-01-01', '2027-01-31')->collected()->amount())->toBe($books->balance('2201')->base->amount());
})->with([['EGP', '48.337'], ['JPY', '149.3'], ['KWD', '0.30715'], ['USD', '1']]);

it('takes the stored rate of the day', function () {
    $issue = fn () => $this->documents->invoice($this->ali, 'USD')->on('2027-01-10')->line('A', '10')->issue();
    expect($issue)->toThrow(ExchangeRateNotFound::class);

    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-10');
    expect($issue()->exchange_rate)->toBe('50')
        ->and($this->documents->invoice($this->ali, 'USD')->on('2027-01-10')->rate(ExchangeRate::of('USD', 'EGP', '51', '2027-01-10'))->line('A', '10')->issue()->exchange_rate)->toBe('51');
});

it('carries dimensions and the context of a role', function () {
    $this->books->dimensions()->create('branch', 'Branch');
    $this->books->dimensions()->addValue('branch', 'CAI', 'Cairo');
    $this->books->roles()->override('sales_revenue', '4102', ['type' => 'service']);
    $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '10', dimensions: ['branch' => 'CAI'], context: ['type' => 'service'])->issue();

    expect($this->books->balance('4102')->base->amount())->toBe('10.00')
        ->and($this->books->incomeStatement(null, '2027-12-31', ['branch', 'CAI'])->netProfit->amount())->toBe('10.00');
});

// ---- notes

it('takes part of an invoice back at its own rate', function () {
    $invoice = $this->documents->invoice($this->ali, 'USD')->on('2027-01-10')->rate('48')->line('A', '100', taxes: ['VAT'])->issue();
    $this->books->rates()->set('USD', 'EGP', '60', '2027-01-20');

    $note = $this->documents->creditNote($invoice)->on('2027-01-20')->line('A', '50', taxes: ['VAT'])->issue();

    expect($note->only(['number', 'currency', 'exchange_rate', 'total']))->toBe(['number' => 'CN-2027-000001', 'currency' => 'USD', 'exchange_rate' => '48', 'total' => 5700])
        ->and($note->original()->first()->is($invoice))->toBeTrue()
        ->and($invoice->refresh()->credited)->toBe(5700)
        ->and(($this->balances)('1201', '4301', '5310'))->toBe(['1201' => '2736.00', '4301' => '0.00', '5310' => '0.00'])
        ->and($this->books->openItems()->of($this->ali)->sole()->openMoney()->amount())->toBe('57.00')
        ->and(fn () => $this->documents->creditNote($invoice)->on('2027-01-20')->line('A', '57.01')->issue())->toThrow(InvalidDocument::class, 'only 57.00 USD')
        ->and(fn () => $this->documents->void($invoice))->toThrow(InvalidDocument::class, 'notes against it');

    $this->documents->creditNote($invoice)->on('2027-01-21')->line('A', '57')->issue();
    expect($this->books->balance('1201')->base->isZero())->toBeTrue();
});

it('settles a note over installments and leaves the rest open once paid', function () {
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->installments(['2027-02-01' => 1, '2027-03-01' => 1])->line('A', '100')->issue();
    $this->documents->creditNote($invoice)->on('2027-01-20')->line('A', '70')->issue();
    expect($this->books->openItems()->of($this->ali)->sole()->open_amount)->toBe(3000);

    $this->books->payments()->receive($this->ali, egp('30'))->on('2027-01-21')->through('main_cash')->against($invoice)->post();
    $note = $this->documents->creditNote($invoice)->on('2027-01-22')->line('A', '30')->issue();

    // Everything was paid, so the customer can have it back.
    $this->books->payments()->refundTo($this->ali, egp('30'))->on('2027-01-23')->through('main_cash')->against($note)->post();
    expect($this->books->balance('1201')->base->isZero())->toBeTrue()
        ->and(fn () => $this->documents->void($note))->toThrow(ItemSettled::class);
});

it('checks what a note is made for', function () {
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '100')->issue();
    $other = Books::open('OTHER');

    expect(fn () => $this->documents->debitNote($invoice))->toThrow(InvalidDocument::class)
        ->and(fn () => $this->documents->creditNote($invoice, 'USD'))->toThrow(InvalidDocument::class)
        ->and($this->documents->creditNote($invoice, 'EGP')->on('2027-01-10')->line('A', '1')->issue()->total)->toBe(100)
        ->and(fn () => $this->documents->creditNote($invoice)->on('2027-01-09')->line('A', '1')->issue())->toThrow(InvalidDocument::class, 'before the original')
        ->and(fn () => $this->documents->creditNote($invoice)->on('2027-01-10')->rate('2')->line('A', '1')->issue())->toThrow(InvalidDocument::class, 'exchange rate')
        ->and(fn () => $other->documents()->creditNote($invoice))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->documents()->void($invoice))->toThrow(EntityMismatch::class);
});

// ---- void

it('voids a document and gives its numbers back to nobody', function () {
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '100', taxes: ['VAT'])->issue();
    $note = $this->documents->creditNote($invoice)->on('2027-01-20')->line('A', '10', taxes: ['VAT'])->issue();

    $this->documents->void($note, '2027-01-25');
    expect($invoice->refresh()->credited)->toBe(0)
        ->and($note->refresh()->voided_on->format('Y-m-d'))->toBe('2027-01-25')
        ->and($this->books->openItems()->of($this->ali)->sole()->isUntouched())->toBeTrue()
        ->and($this->documents->void($invoice)->voided_on->format('Y-m-d'))->toBe('2027-01-10')
        ->and(($this->balances)('1201', '4101', '4190', '2201'))->each->toBe('0.00')
        ->and(fn () => $this->documents->void($invoice))->toThrow(DocumentVoided::class)
        ->and(fn () => $this->documents->creditNote($invoice)->on('2027-01-26')->line('A', '1')->issue())->toThrow(DocumentVoided::class)
        ->and($this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '1')->issue()->number)->toBe('INV-2027-000002');
});

it('does not void what was paid', function () {
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '100')->issue();
    $payment = $this->books->payments()->receive($this->ali, egp('1'))->on('2027-01-11')->through('main_cash')->against($invoice)->post();
    expect(fn () => $this->documents->void($invoice))->toThrow(ItemSettled::class)->and($invoice->refresh()->isVoided())->toBeFalse();

    $this->books->payments()->void($payment);
    expect($this->documents->void($invoice)->isVoided())->toBeTrue();
});

// ---- purchases

it('accepts a supplier number once', function () {
    $bill = fn (string $reference, ?Customer $supplier = null) => $this->documents->bill($supplier ?? $this->ali)->on('2027-01-10')->reference($reference)->line('A', '10', account: 'inventory')->issue();
    $first = $bill('F-77');

    expect(fn () => $bill(' f-77 '))->toThrow(DuplicateReference::class)
        ->and($bill('F-77', Customer::query()->create(['name' => 'Mona']))->reference)->toBe('F-77')
        ->and($bill('F-78')->reference)->toBe('F-78')
        ->and($this->books->openItems()->behind($first)[0]->reference)->toBe('F-77');

    // A voided one was a mistake, so it can be entered again.
    $this->documents->void($first);
    expect($bill('F-77')->total)->toBe(1000);

    // Sales may repeat a reference, such as a purchase order.
    $sale = fn () => $this->documents->invoice($this->ali)->on('2027-01-10')->reference('PO-1')->line('A', '10')->issue();
    expect($sale()->reference)->toBe($sale()->reference);
});

// ---- credit limits

it('stops an invoice above the credit limit', function () {
    $limits = $this->books->creditLimits();
    $limits->set($this->ali, egp('1000'));
    $invoice = fn (string $amount) => $this->documents->invoice($this->ali, 'USD')->on('2027-01-10')->rate('50')->line('A', $amount);

    $invoice('15')->issue();
    expect($limits->used($this->ali)->amount())->toBe('750.00')
        ->and($limits->of($this->ali)->amount())->toBe('1000.00')
        ->and(fn () => $invoice('5.01')->issue())->toThrow(CreditLimitExceeded::class, '1000.50 EGP')
        ->and($invoice('5')->issue()->total)->toBe(500)
        ->and($invoice('5')->ignoreCreditLimit()->issue()->total)->toBe(500);

    $this->books->payments()->receive($this->ali, egp('900'))->on('2027-01-11')->through('main_cash')->post();
    expect($limits->used($this->ali)->amount())->toBe('350.00');

    $limits->set($this->ali, null);
    expect($limits->of($this->ali))->toBeNull()->and($invoice('5000')->issue()->total)->toBe(500000)
        ->and(fn () => $limits->set($this->ali, usd('1')))->toThrow(CurrencyMismatch::class)
        ->and(fn () => $limits->set($this->ali, egp('-1')))->toThrow(InvalidDocument::class)
        ->and(fn () => $limits->set(new Customer, egp('1')))->toThrow(InvalidDocument::class);
});

// ---- retries

it('issues once for one key', function () {
    $issue = fn (string $price) => $this->documents->bill($this->ali)->on('2027-01-10')->reference('R')->idempotencyKey('k')->line('A', $price, account: 'inventory')->issue();
    $first = $issue('10');

    expect($issue('10')->id)->toBe($first->id)
        ->and(fn () => $issue('11'))->toThrow(IdempotencyConflict::class)
        ->and(JournalEntry::query()->count())->toBe(1);
});

it('tells different requests apart', function (Closure $change) {
    $issue = fn (Closure $change) => $change($this->documents->invoice($this->ali)->on('2027-01-10')->idempotencyKey('k'))->line('A', '10')->issue();
    $issue(fn ($document) => $document);
    expect(fn () => $issue($change))->toThrow(IdempotencyConflict::class);
})->with([
    [fn ($document) => $document->on('2027-01-11')],
    [fn ($document) => $document->dueOn('2027-01-11')],
    [fn ($document) => $document->rate('1')],
    [fn ($document) => $document->discount('1%')],
    [fn ($document) => $document->pricesIncludeTax()],
    [fn ($document) => $document->reference('X')],
    [fn ($document) => $document->line('B', '1')],
]);

it('tells every part of a line and of its document apart', function (Closure $other) {
    $first = fn () => $this->documents->bill($this->ali)->on('2027-01-10')->idempotencyKey('k')->line('A', '10', account: 'inventory');
    $first()->issue();

    expect($first()->issue()->number)->toBe('BILL-2027-000001')
        ->and(fn () => $other->bindTo($this)()->idempotencyKey('k')->issue())->toThrow(IdempotencyConflict::class);
})->with([
    'kind' => [fn () => $this->documents->debitNote($this->ali)->on('2027-01-10')->line('A', '10', account: 'inventory')],
    'party' => [fn () => $this->documents->bill(Customer::query()->create(['name' => 'Mona']))->on('2027-01-10')->line('A', '10', account: 'inventory')],
    'kind of party' => [fn () => $this->documents->bill(Supplier::query()->findOrFail($this->ali->id))->on('2027-01-10')->line('A', '10', account: 'inventory')],
    'currency' => [fn () => $this->documents->bill($this->ali, 'USD')->on('2027-01-10')->line('A', '10', account: 'inventory')],
    'description' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('B', '10', account: 'inventory')],
    'price' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '11', account: 'inventory')],
    'quantity' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '10', '2', account: 'inventory')],
    'role' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '10', account: 'general_expense')],
    'account' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '10', account: $this->books->account('1301'))],
    'discount' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '10', account: 'inventory', discount: egp('1'))],
    'taxes' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '10', account: 'inventory', taxes: ['VAT'])],
    'dimensions' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '10', account: 'inventory', dimensions: ['branch' => 'CAI'])],
    'context' => [fn () => $this->documents->bill($this->ali)->on('2027-01-10')->line('A', '10', account: 'inventory', context: ['type' => 'raw'])],
]);

it('tells the notes of two invoices apart', function () {
    $invoice = fn () => $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '10')->issue();
    $note = fn ($original) => $this->documents->creditNote($original)->on('2027-01-10')->idempotencyKey('k')->line('A', '1')->issue();
    $first = $invoice();
    $issued = $note($first);

    expect($note($first)->id)->toBe($issued->id)->and(fn () => $note($invoice()))->toThrow(IdempotencyConflict::class);
});

it('recognises a retry however the same thing is written', function () {
    $issue = fn (ExchangeRate|string $rate, Tax|string $tax, string $key) => $this->documents->invoice($this->ali, 'USD')->on('2027-01-10')->rate($rate)->idempotencyKey($key)->line('A', '10', taxes: [$tax])->issue();
    $first = $issue('50', 'VAT', 'k');

    expect($issue(ExchangeRate::of('USD', 'EGP', '50', '2027-01-10'), $this->books->taxes()->resolve('VAT'), 'k')->id)->toBe($first->id)
        ->and($issue('50', 'VAT', 'another')->id)->not->toBe($first->id);

    // A retry finds the document even after the feature was switched off.
    $this->books->features()->disable('receivables');
    expect($issue('50', 'VAT', 'k')->id)->toBe($first->id);
});

it('keeps the keys, references and limits of two entities apart', function () {
    $other = Books::open('OTHER');
    $bill = fn ($books, string $price) => $books->documents()->bill($this->ali)->on('2027-01-10')->reference('F-1')->idempotencyKey('k')->line('A', $price, account: 'inventory')->issue();

    expect($bill($this->books, '10')->number)->toBe('BILL-2027-000001')
        ->and($bill($other, '20')->number)->toBe('BILL-2027-000001');

    $other->creditLimits()->set($this->ali, egp('1'));
    $other->documents()->invoice($this->ali)->on('2027-01-10')->ignoreCreditLimit()->line('A', '100')->issue();

    expect($this->books->creditLimits()->of($this->ali))->toBeNull()
        ->and($this->books->creditLimits()->used($this->ali)->isZero())->toBeTrue()
        ->and($this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '100')->issue()->total)->toBe(10000);
});

it('writes down who issued and voided what', function () {
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '100')->issue();
    $this->documents->void($invoice);
    $this->books->creditLimits()->set($this->ali, egp('5'));
    $this->books->creditLimits()->set($this->ali, null);
    $events = fn (string $event) => AuditEvent::query()->where('event', $event)->orderBy('id')->get();

    expect($events('document.issued')->sole()->only(['entity_id', 'subject_id', 'payload']))->toEqual(['entity_id' => $this->books->entity->id, 'subject_id' => $invoice->id, 'payload' => ['number' => 'INV-2027-000001', 'total' => '100.00 EGP']])
        ->and($events('document.voided')->sole()->payload)->toBe(['number' => 'INV-2027-000001'])
        ->and($events('credit_limit.set')->pluck('payload')->all())->toEqual([
            ['party_type' => $this->ali->getMorphClass(), 'party_id' => (string) $this->ali->id, 'limit' => '5.00 EGP'],
            ['party_type' => $this->ali->getMorphClass(), 'party_id' => (string) $this->ali->id, 'limit' => null],
        ]);
});

it('describes the entry so that it can be traced', function () {
    $bill = $this->documents->bill($this->ali)->on('2027-01-10')->reference('F-9')->line('Paper', '10', account: 'general_expense', taxes: ['VAT'])->issue();
    $lines = $bill->entry->lines()->get();

    expect($bill->entry->memo)->toBe('BILL-2027-000001')
        ->and($lines->pluck('reference')->all())->toBe(['F-9', 'F-9', 'F-9'])
        ->and($lines->pluck('description')->all())->toBe([null, 'Paper', 'VAT'])
        ->and($lines->every(fn ($line) => $line->party_id === (string) $this->ali->id))->toBeTrue()
        ->and($this->documents->void($bill)->entry->reversal->memo)->toBe('Void of BILL-2027-000001');
});

it('allows a limit of nothing and one that is just reached', function () {
    $this->books->creditLimits()->set($this->ali, egp('0'));
    expect(fn () => $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '0.01')->issue())->toThrow(CreditLimitExceeded::class)
        // Taking back or buying does not raise what a customer owes.
        ->and($this->documents->creditNote($this->ali)->on('2027-01-10')->line('A', '5')->issue()->total)->toBe(500)
        ->and($this->documents->bill($this->ali)->on('2027-01-10')->line('A', '5', account: 'inventory')->issue()->total)->toBe(500)
        ->and($this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '5')->issue()->total)->toBe(500);
});

it('takes the longest numbers a line can hold', function () {
    $quantity = '1.'.str_repeat('0', 37).'1';
    expect($this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '1', $quantity)->issue()->lines->sole()->quantity)->toBe($quantity)
        ->and(fn () => $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '1', $quantity.'1')->issue())->toThrow(InvalidDocument::class, 'quantity');
});

// ---- refusals

it('refuses what makes no sense', function (Closure $build, string $exception = InvalidDocument::class, string $message = '') {
    expect(fn () => $build->bindTo($this)($this->documents)->issue())->toThrow($exception, $message)
        ->and(Document::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
})->with([
    'no date' => [fn ($documents) => $documents->invoice($this->ali)->line('A', '1'), InvalidDocument::class, 'needs a date'],
    'no lines' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10'), InvalidDocument::class, 'needs a line'],
    'no installments' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->installments([])->line('A', '1'), InvalidDocument::class, 'due date'],
    'due before' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->dueOn('2027-01-09')->line('A', '1'), InvalidDocument::class, 'before its own date'],
    'zero' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '0'), InvalidDocument::class, 'above zero'],
    'negative price' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '-1'), InvalidDocument::class, 'not negative'],
    'zero quantity' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1', '0'), InvalidDocument::class, 'quantity above zero'],
    'price as text' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', 'cheap'), InvalidDocument::class, 'valid price'],
    'long price' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1.'.str_repeat('1', 40)), InvalidDocument::class, 'too long'],
    'discount as text' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1', discount: '5'), InvalidDocument::class, 'percentage'],
    'discount above' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1')->discount('100.1%'), InvalidDocument::class, 'between zero'],
    'negative percentage' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1')->discount('-1%'), InvalidDocument::class, 'between zero'],
    'discount amount above' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1', discount: egp('1.01')), InvalidDocument::class, 'between zero'],
    'discount below' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1')->discount(egp('-1')), InvalidDocument::class, 'between zero'],
    'discount currency' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1')->discount(usd('1')), CurrencyMismatch::class],
    'purchase without account' => [fn ($documents) => $documents->bill($this->ali)->on('2027-01-10')->line('A', '1'), InvalidDocument::class, 'needs an account'],
    'unsaved party' => [fn ($documents) => $documents->invoice(new Customer)->on('2027-01-10')->line('A', '1'), InvalidDocument::class, 'saved first'],
    'tax twice' => [fn ($documents) => $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1', taxes: ['VAT', 'VAT']), InvalidTax::class, 'twice'],
    'closed month' => [function ($documents) {
        $this->books->periods()->close($this->books->periods()->on('2027-01-10'));

        return $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1');
    }, PeriodClosed::class],
    'feature off' => [function ($documents) {
        $this->books->features()->disable('receivables');

        return $documents->invoice($this->ali)->on('2027-01-10')->line('A', '1');
    }, FeatureDisabled::class],
]);

it('rounds taxes over the document when asked to', function () {
    config(['accounting.finance.taxes.rounding' => 'document']);
    $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '0.25', taxes: ['VAT'])->line('B', '0.25', taxes: ['VAT'])->line('C', '0.25', taxes: ['VAT'])->issue();
    expect($invoice->tax)->toBe(11);
});

it('names a kind without a number format after itself', function () {
    config(['accounting.finance.numbers' => []]);
    expect($this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '1')->issue()->number)->toBe('INVOICE-2027-000001');
    config(['accounting.finance.numbers' => ['bill' => 'B{number}']]);
    expect($this->documents->bill($this->ali)->on('2027-01-10')->line('A', '1', account: 'inventory')->issue()->number)->toBe('B000001');
});

it('works in a host that enforces a morph map', function () {
    Relation::requireMorphMap();
    Relation::morphMap(['customer' => Customer::class]);

    try {
        $invoice = $this->documents->invoice($this->ali)->on('2027-01-10')->line('A', '10')->issue();
        $payment = $this->books->payments()->receive($this->ali, egp('10'))->on('2027-01-10')->through('main_cash')->against($invoice)->post();

        expect($payment->refresh()->entry->source->is($payment))->toBeTrue()
            ->and($invoice->party_type)->toBe('customer')
            ->and($this->books->parties()->receivablesAging('2027-01-10')->rows)->toBe([]);
    } finally {
        Relation::requireMorphMap(false);
        Relation::$morphMap = array_diff(Relation::$morphMap, [Customer::class]);
    }
});

it('starts the numbers again every year, unless the format has no year', function () {
    $this->books->periods()->createYear('2028-01-01');
    $issue = fn (string $on) => $this->documents->invoice($this->ali)->on($on)->line('A', '1')->issue()->number;

    expect([$issue('2027-01-10'), $issue('2028-01-10'), $issue('2027-02-10'), $issue('2028-02-10')])
        ->toBe(['INV-2027-000001', 'INV-2028-000001', 'INV-2027-000002', 'INV-2028-000002']);

    config(['accounting.finance.numbers.invoice' => 'S{number}', 'accounting.entries.number_padding' => 3]);
    expect([$issue('2027-03-10'), $issue('2028-03-10'), $issue('2027-04-10')])->toBe(['S001', 'S002', 'S003']);
});
