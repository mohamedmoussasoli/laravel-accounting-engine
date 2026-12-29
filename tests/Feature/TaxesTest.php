<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidTax;
use MohamedMoussaSoli\Accounting\Exceptions\TaxNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\TaxRateNotFound;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->taxes = $this->books->taxes();
    $this->ali = Customer::query()->create(['name' => 'Ali']);
});

it('keeps the rates of a tax over time', function () {
    $vat = $this->taxes->create('VAT', ['en' => 'Value added tax', 'ar' => 'ضريبة القيمة المضافة'], '13', '2016-09-08');
    $this->taxes->setRate('VAT', '14.0', '2017-07-01');

    expect($this->taxes->rateOn('VAT', '2017-06-30'))->toBe('13')
        ->and($this->taxes->rateOn($vat, '2017-07-01'))->toBe('14')
        ->and($vat->displayName('ar'))->toBe('ضريبة القيمة المضافة')
        ->and(fn () => $this->taxes->rateOn('VAT', '2016-09-07'))->toThrow(TaxRateNotFound::class);

    $this->taxes->setRate('VAT', '15', '2017-07-01');
    expect($this->taxes->rateOn('VAT', '2027-01-01'))->toBe('15')
        ->and($this->taxes->all()->sole()->rates->pluck('percent')->all())->toBe(['13', '15']);
});

it('refuses a wrong tax', function (Closure $create, string $exception) {
    expect(fn () => $create->call($this))->toThrow($exception);
})->with([
    'code' => [fn () => $this->taxes->create('no spaces', 'X', '1', '2027-01-01'), InvalidTax::class],
    'text' => [fn () => $this->taxes->create('X', 'X', 'much', '2027-01-01'), InvalidTax::class],
    'negative' => [fn () => $this->taxes->create('X', 'X', '-1', '2027-01-01'), InvalidTax::class],
    'huge' => [fn () => $this->taxes->create('X', 'X', '1000.1', '2027-01-01'), InvalidTax::class],
    'too precise' => [fn () => $this->taxes->create('X', 'X', '0.00000000001', '2027-01-01'), InvalidTax::class],
    'role' => [fn () => $this->taxes->create('X', 'X', '1', '2027-01-01', salesRole: 'nowhere'), AccountRoleNotMapped::class],
    'role on purchases' => [fn () => $this->taxes->create('X', 'X', '1', '2027-01-01', purchaseRole: 'nowhere'), AccountRoleNotMapped::class],
    'taken' => [function () {
        $this->taxes->create('X', 'X', '1', '2027-01-01');
        $this->taxes->create('X', 'X', '1', '2027-01-01');
    }, InvalidTax::class],
    'unknown' => [fn () => $this->taxes->resolve('X'), TaxNotFound::class],
    'other entity' => [fn () => $this->taxes->resolve(Books::open('OTHER')->taxes()->create('X', 'X', '1', '2027-01-01')), TaxNotFound::class],
]);

it('accepts the edges of a rate', function (string $given, string $stored) {
    $this->taxes->create('X', 'X', $given, '2027-01-01');
    expect($this->taxes->rateOn('X', '2027-01-01'))->toBe($stored);
})->with([['0', '0'], ['1000', '1000'], ['0.5000', '0.5'], ['0.0000000001', '0.0000000001'], ['100', '100']]);

it('keeps wrong taxes off a line', function (Closure $prepare, string $message, string $kind = 'invoice') {
    $prepare->call($this);
    expect(fn () => $this->books->documents()->{$kind}($this->ali)->on('2027-01-10')->line('A', '1', account: 'general_expense', taxes: ['X'])->issue())->toThrow(InvalidTax::class, $message);
})->with([
    [fn () => $this->taxes->createWithheld('X', 'X', '1', '2027-01-01'), 'withheld'],
    [fn () => $this->taxes->create('X', 'X', '1', '2027-01-01', salesRole: null), 'not charged on sales'],
    [fn () => $this->taxes->setActive($this->taxes->create('X', 'X', '1', '2027-01-01'), false), 'not active'],
]);

it('withholds part of a payment', function () {
    $this->taxes->createWithheld('WHT', 'Withholding', '1', '2027-01-01');
    $bill = $this->books->documents()->bill($this->ali)->on('2027-01-10')->line('Goods', '333.33', account: 'inventory')->issue();
    $held = $this->taxes->withheld('WHT', $bill->netMoney(), '2027-01-20');

    $this->books->payments()->pay($this->ali, $bill->totalMoney()->minus($held))->on('2027-01-20')->through('main_bank')->against($bill)->deduct('withholding_payable', $held)->post();

    expect($held->amount())->toBe('3.33')
        ->and($this->books->balance('2210')->base->amount())->toBe('3.33')
        ->and($this->books->balance('2101')->base->isZero())->toBeTrue();

    $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');
    expect(fn () => $this->taxes->withheld('VAT', egp('1'), '2027-01-20'))->toThrow(InvalidTax::class);
    $this->taxes->setActive('WHT', false);
    expect(fn () => $this->taxes->withheld('WHT', egp('1'), '2027-01-20'))->toThrow(InvalidTax::class);
});

it('can be switched off', function () {
    $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');
    $this->books->features()->disable('taxes');

    expect(fn () => $this->books->documents()->invoice($this->ali)->on('2027-01-10')->line('A', '1', taxes: ['VAT'])->issue())->toThrow(FeatureDisabled::class)
        ->and(fn () => $this->taxes->withheld('VAT', egp('1'), '2027-01-20'))->toThrow(FeatureDisabled::class)
        ->and($this->books->documents()->invoice($this->ali)->on('2027-01-10')->line('A', '1')->issue()->tax)->toBe(0);
});

it('reports what is due, equal to the ledger', function () {
    $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');
    $this->taxes->create('TBL', 'Table tax', '5', '2027-01-01', purchaseRole: null, includedInBase: true);
    $documents = $this->books->documents();

    $invoice = $documents->invoice($this->ali, 'USD')->on('2027-01-10')->rate('48.333')->line('A', '100', taxes: ['TBL', 'VAT'])->issue();
    $documents->creditNote($invoice)->on('2027-01-20')->line('A', '10', taxes: ['TBL', 'VAT'])->issue();
    $documents->bill($this->ali)->on('2027-01-15')->line('B', '200', account: 'inventory', taxes: ['TBL', 'VAT'])->issue();
    $wrong = $documents->invoice($this->ali)->on('2027-01-25')->line('C', '1000', taxes: ['VAT'])->issue();
    $documents->void($wrong, '2027-02-05');

    $january = $this->books->taxReport('2027-01-01', '2027-01-31');
    $february = $this->books->taxReport('2027-02-01', '2027-02-28');
    $rows = array_map(fn (array $row) => [$row['tax'], $row['on'], $row['recoverable'], $row['taxable'], $row['amount']], $january->jsonSerialize()['rows']);

    expect($rows)->toBe([
        ['TBL', 'sales', true, '4349.97', '217.49'],
        ['VAT', 'sales', true, '5567.47', '779.45'],
        ['TBL', 'purchases', false, '200.00', '10.00'],
        ['VAT', 'purchases', true, '210.00', '29.40'],
    ])
        ->and($january->collected()->amount())->toBe($this->books->balance('2201', '2027-01-31')->base->amount())
        ->and($january->recovered()->amount())->toBe($this->books->balance('1410', '2027-01-31')->base->amount())
        ->and($january->due()->amount())->toBe('967.54')
        ->and($february->due()->amount())->toBe('-140.00')
        ->and($february->rows)->toHaveCount(1)
        ->and($january->toCsv())->toContain('VAT,VAT,14,purchases,yes,210.00,29.40')->toContain('purchases,no,200.00')
        ->and($january->jsonSerialize()['due'])->toBe('967.54')
        ->and($this->books->taxReport('2027-03-01', '2027-03-31')->rows)->toBe([])
        ->and(fn () => $this->books->taxReport('2027-02-01', '2027-01-31'))->toThrow(InvalidDate::class);
});

it('writes down every change of a tax', function () {
    $tax = $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');
    $this->taxes->setRate('VAT', '15.50', '2028-01-01');
    $this->taxes->setActive($tax, false);
    $events = AuditEvent::query()->where('event', 'like', 'tax.%')->orderBy('id')->get();

    expect($events->map(fn (AuditEvent $event) => [$event->event, $event->payload])->all())->toEqual([
        ['tax.created', ['code' => 'VAT']],
        ['tax.rate_set', ['code' => 'VAT', 'percent' => '14', 'from' => '2027-01-01']],
        ['tax.rate_set', ['code' => 'VAT', 'percent' => '15.5', 'from' => '2028-01-01']],
        ['tax.status_changed', ['code' => 'VAT', 'active' => false]],
    ])
        ->and($events->pluck('subject_id')->unique()->all())->toEqual([(string) $tax->id])
        ->and($events->pluck('entity_id')->unique()->all())->toBe([$this->books->entity->id]);
});

it('keeps the taxes of two entities apart', function () {
    $other = Books::open('OTHER');
    $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');
    $other->taxes()->create('VAT', 'VAT', '5', '2027-01-01');
    $other->taxes()->create('ABC', 'ABC', '1', '2027-01-01');
    $other->documents()->invoice($this->ali)->on('2027-01-10')->line('A', '100', taxes: ['VAT'])->issue();

    expect($this->taxes->all()->pluck('code')->all())->toBe(['VAT'])
        ->and($other->taxes()->all()->pluck('code')->all())->toBe(['ABC', 'VAT'])
        ->and($this->taxes->rateOn('VAT', '2027-01-10'))->toBe('14')
        ->and($this->books->taxReport('2027-01-01', '2027-01-31')->rows)->toBe([])
        ->and($other->taxReport('2027-01-01', '2027-01-31')->due()->amount())->toBe('5.00');
});

it('takes codes of up to fifty characters', function (string $code, bool $isValid) {
    $create = fn () => $this->taxes->create($code, 'X', '1', '2027-01-01');
    $isValid ? expect($create()->code)->toBe($code) : expect($create)->toThrow(InvalidTax::class);
})->with([[str_repeat('A', 50), true], [str_repeat('A', 51), false], ['a.B_c-9', true], ['9', true], ['', false], ['-A', false], ["A\n", false], ['A B', false]]);

it('withholds to the nearest piaster', function (string $taxable, string $held) {
    $this->taxes->createWithheld('WHT', 'Withholding', '0.5', '2027-01-01');
    expect($this->taxes->withheld('WHT', egp($taxable), '2027-01-01')->amount())->toBe($held);
})->with([['100', '0.50'], ['1', '0.01'], ['0.99', '0.00'], ['3', '0.02'], ['2.99', '0.01']]);

it('reports the first and the last day of the period', function () {
    $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');

    foreach (['2027-01-31', '2027-02-01', '2027-02-28', '2027-03-01'] as $day) {
        $this->books->documents()->invoice($this->ali)->on($day)->line('A', '100', taxes: ['VAT'])->issue();
    }

    expect($this->books->taxReport('2027-02-01', '2027-02-28')->due()->amount())->toBe('28.00')
        ->and($this->books->taxReport('2027-02-01', '2027-02-01')->due()->amount())->toBe('14.00');
});

it('exports the return, one row per rate', function () {
    $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');
    $this->taxes->setRate('VAT', '9', '2027-01-20');
    $this->taxes->create('LEVY', 'Levy, local', '5', '2027-01-01', purchaseRole: null);
    $documents = $this->books->documents();
    $documents->invoice($this->ali)->on('2027-01-10')->line('A', '100', taxes: ['VAT'])->issue();
    $documents->invoice($this->ali)->on('2027-01-20')->line('A', '100', taxes: ['VAT'])->issue();
    $documents->bill($this->ali)->on('2027-01-10')->line('A', '50', account: 'inventory', taxes: ['VAT', 'LEVY'])->issue();
    $report = $this->books->taxReport('2027-01-01', '2027-01-31');

    expect($report->jsonSerialize())->toBe([
        'currency' => 'EGP',
        'from' => '2027-01-01',
        'to' => '2027-01-31',
        'rows' => [
            ['tax' => 'VAT', 'name' => 'VAT', 'percent' => '9', 'on' => 'sales', 'recoverable' => true, 'taxable' => '100.00', 'amount' => '9.00'],
            ['tax' => 'VAT', 'name' => 'VAT', 'percent' => '14', 'on' => 'sales', 'recoverable' => true, 'taxable' => '100.00', 'amount' => '14.00'],
            ['tax' => 'LEVY', 'name' => 'Levy, local', 'percent' => '5', 'on' => 'purchases', 'recoverable' => false, 'taxable' => '50.00', 'amount' => '2.50'],
            ['tax' => 'VAT', 'name' => 'VAT', 'percent' => '14', 'on' => 'purchases', 'recoverable' => true, 'taxable' => '50.00', 'amount' => '7.00'],
        ],
        'collected' => '23.00',
        'recovered' => '7.00',
        'due' => '16.00',
    ])->and(array_map('trim', explode("\n", trim($report->toCsv()))))->toBe([
        'tax,name,percent,on,recoverable,taxable,amount',
        'VAT,VAT,9,sales,yes,100.00,9.00',
        'VAT,VAT,14,sales,yes,100.00,14.00',
        'LEVY,"Levy, local",5,purchases,no,50.00,2.50',
        'VAT,VAT,14,purchases,yes,50.00,7.00',
    ]);
});

it('lists a tax without an amount, but not one that was taken back whole', function () {
    $this->taxes->create('ZERO', 'Zero rated', '0', '2027-01-01');
    $this->taxes->create('VAT', 'VAT', '14', '2027-01-01');
    $invoice = $this->books->documents()->invoice($this->ali)->on('2027-01-10')->line('A', '100', taxes: ['VAT'])->line('B', '30', taxes: ['ZERO'])->issue();
    $this->books->documents()->creditNote($invoice)->on('2027-01-11')->line('A', '100', taxes: ['VAT'])->issue();

    $row = $this->books->taxReport('2027-01-01', '2027-01-31')->rows;
    expect($row)->toHaveCount(1)->and($row[0]->tax->code)->toBe('ZERO')->and($row[0]->taxable->amount())->toBe('30.00');
});

it('keeps what was recovered apart from what was not, once a tax changes', function () {
    $tax = $this->taxes->create('LEVY', 'Levy', '10', '2027-01-01', purchaseRole: null);
    $buy = fn () => $this->books->documents()->bill($this->ali)->on('2027-01-10')->line('A', '100', account: 'inventory', taxes: ['LEVY'])->issue();
    $buy();
    $tax->update(['purchase_role' => 'vat_input']);
    $buy();
    $report = $this->books->taxReport('2027-01-01', '2027-01-31');

    expect(array_map(fn ($row) => [$row->recoverable, $row->amount->amount()], $report->rows))->toBe([[false, '10.00'], [true, '10.00']])
        ->and($report->recovered()->amount())->toBe('10.00');
});
