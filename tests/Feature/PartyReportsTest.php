<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReportLayout;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Subledger\Aging;
use MohamedMoussaSoli\Accounting\Subledger\AgingRow;
use MohamedMoussaSoli\Accounting\Subledger\StatementLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Supplier;

beforeEach(function () {
    $this->books = Books::open();
    [$this->ali, $this->mona] = [Customer::query()->create(['name' => 'Ali']), Customer::query()->create(['name' => 'Mona'])];
    $this->sell = fn (Customer $customer, $amount, string $on, string $due, ?string $rate = null) => $this->books->documents()->invoice($customer, $amount->currency)->on($on)->dueOn($due)->rate($rate)->line('A', $amount->amount())->issue();
    $this->collect = fn (Customer $customer, $amount, string $on, ?string $rate = null) => $this->books->payments()->receive($customer, $amount)->on($on)->through('main_bank')->rate($rate);
});

function agingRows(Aging $aging): array
{
    return array_map(fn (AgingRow $row) => [$row->party->id, ...array_map(fn ($bucket) => $bucket->amount(), $row->buckets), $row->unapplied->amount()], $aging->rows);
}

it('sorts what is open by how late it is', function () {
    foreach (['2027-06-30', '2027-06-29', '2027-05-31', '2027-05-30', '2027-05-01', '2027-04-30', '2027-04-01', '2027-03-31'] as $index => $due) {
        ($this->sell)($this->ali, egp((string) (2 ** $index)), '2027-01-10', $due);
    }

    ($this->collect)($this->mona, egp('7'), '2027-06-01')->post();
    $aging = $this->books->parties()->receivablesAging('2027-06-30');

    expect($aging->labels())->toBe(['not_due', '1-30', '31-60', '61-90', '91+'])
        ->and(agingRows($aging))->toBe([
            [(string) $this->ali->id, '1.00', '6.00', '24.00', '96.00', '128.00', '0.00'],
            [(string) $this->mona->id, '0.00', '0.00', '0.00', '0.00', '0.00', '7.00'],
        ])
        ->and($aging->rows[1]->total()->amount())->toBe('-7.00')
        ->and($aging->total()->amount())->toBe('248.00')
        ->and($this->books->parties()->receivablesAging('2027-06-30', days: [10])->labels())->toBe(['not_due', '1-10', '11+'])
        ->and($aging->toCsv())->toContain('party,not_due,1-30')->toContain('"'.class_basename(Customer::class)." #{$this->mona->id}\"")
        ->and($aging->jsonSerialize()['rows'][0])->toMatchArray(['party_id' => (string) $this->ali->id, '91+' => '128.00', 'total' => '255.00'])
        ->and($aging->jsonSerialize()['total'])->toBe('248.00');
});

it('shows a day in the past as it was', function () {
    $invoice = ($this->sell)($this->ali, usd('100'), '2027-01-10', '2027-01-31', '48');
    $payment = ($this->collect)($this->ali, usd('60'), '2027-02-10', '50')->against($invoice)->post();
    $this->books->payments()->void($payment, '2027-03-10');
    $parties = $this->books->parties();

    $on = fn (string $day, ?string $currency = null) => $parties->receivablesAging($day, $currency)->total()->amount();

    expect([$on('2027-01-09'), $on('2027-01-10'), $on('2027-02-09'), $on('2027-02-10'), $on('2027-03-09'), $on('2027-03-10')])
        ->toBe(['0.00', '4800.00', '4800.00', '1920.00', '1920.00', '4800.00'])
        ->and([$on('2027-02-10', 'USD'), $on('2027-03-10', 'USD'), $on('2027-03-10', 'EGP')])->toBe(['40.00', '100.00', '0.00']);
});

it('ages what is owed to suppliers', function () {
    $this->books->documents()->bill($this->ali)->on('2027-01-10')->dueOn('2027-01-20')->line('A', '10', account: 'inventory')->issue();
    $this->books->payments()->pay($this->ali, egp('4'))->on('2027-01-15')->through('main_cash')->post();

    $aging = $this->books->parties()->payablesAging('2027-01-25');
    expect(agingRows($aging))->toBe([[(string) $this->ali->id, '0.00', '10.00', '0.00', '0.00', '0.00', '4.00']])
        ->and($aging->total()->amount())->toBe('6.00')
        ->and($this->books->parties()->receivablesAging('2027-01-25')->rows)->toBe([]);
});

it('refuses buckets that do not rise', function (array $days) {
    expect(fn () => $this->books->parties()->receivablesAging('2027-01-25', days: $days))->toThrow(InvalidReportLayout::class);
})->with([[[]], [[0, 30]], [[30, 30]], [[60, 30]]]);

it('always adds up to the ledger, on any day', function () {
    mt_srand(11);
    $day = fn (int $from, int $to) => date('Y-m-d', strtotime('2027-01-01') + mt_rand($from, $to) * 86400);

    for ($step = 0; $step < 30; $step++) {
        $customer = mt_rand(0, 1) ? $this->ali : $this->mona;
        $foreign = (bool) mt_rand(0, 1);
        $amount = $foreign ? usd((string) mt_rand(1, 99)) : egp((string) mt_rand(1, 999));
        $rate = $foreign ? '4'.mt_rand(5, 9).'.'.mt_rand(100, 999) : null;
        $on = $day(0, 150);

        $done = mt_rand(0, 2) === 0
            ? ($this->sell)($customer, $amount, $on, $on, $rate)
            : ($this->collect)($customer, $amount, $on, $rate)->settleOldest()->post();

        if (mt_rand(0, 4) === 0 && $done instanceof Payment) {
            $this->books->payments()->void($done, $day(151, 180));
        }
    }

    foreach ([20, 60, 100, 150, 160, 200] as $offset) {
        $on = $day($offset, $offset);
        $ledger = fn (string $code) => $this->books->balance($code, $on)->base;
        $aging = $this->books->parties()->receivablesAging($on);
        $statement = $this->books->parties()->statement($this->ali, null, $on)->closing->plus($this->books->parties()->statement($this->mona, null, $on)->closing);

        expect($aging->total()->amount())->toBe($ledger('1201')->minus($ledger('2120'))->amount(), $on)
            ->and($statement->amount())->toBe($aging->total()->amount());
    }

    expect($this->books->verifier()->problems())->toBe([]);
});

it('lists the movements of a party with a running balance', function () {
    $invoice = ($this->sell)($this->ali, usd('100'), '2027-01-10', '2027-01-31', '48');
    ($this->collect)($this->ali, usd('40'), '2027-02-10', '50')->against($invoice)->reference('TRX')->post();
    ($this->sell)($this->ali, egp('5'), '2027-02-11', '2027-02-11');
    ($this->sell)($this->mona, egp('9'), '2027-02-11', '2027-02-11');
    $this->books->documents()->bill($this->ali)->on('2027-02-12')->line('A', '10', account: 'inventory')->issue();

    $rows = fn ($statement) => array_map(fn (StatementLine $row) => [$row->line->entry->entry_date->format('m-d'), $row->debit->amount(), $row->credit->amount(), $row->balance->amount()], $statement->lines);
    $all = $this->books->parties()->statement($this->ali, '2027-02-01', '2027-02-28');
    $dollars = $this->books->parties()->statement($this->ali, null, '2027-02-28', 'USD');

    expect($all->opening->amount())->toBe('4800.00')
        ->and($rows($all))->toBe([['02-10', '0.00', '1920.00', '2880.00'], ['02-11', '5.00', '0.00', '2885.00'], ['02-12', '0.00', '10.00', '2875.00']])
        ->and($all->closing->amount())->toBe('2875.00')
        ->and($rows($dollars))->toBe([['01-10', '100.00', '0.00', '100.00'], ['02-10', '0.00', '40.00', '60.00']])
        ->and($all->jsonSerialize())->toMatchArray(['currency' => 'EGP', 'from' => '2027-02-01', 'opening' => '4800.00', 'closing' => '2875.00'])
        ->and($all->jsonSerialize()['lines'][0])->toMatchArray(['date' => '2027-02-10', 'reference' => 'INV-2027-000001', 'credit' => '1920.00'])
        ->and($all->toCsv())->toContain('Opening balance')->toContain('2880.00')
        ->and($this->books->parties()->statement($this->ali, '2027-02-01', '2027-02-28', 'USD')->opening->amount())->toBe('100.00')
        ->and(fn () => $this->books->parties()->statement($this->ali, '2027-02-01', '2027-01-01'))->toThrow(InvalidDate::class);
});

it('leaves out a pure correction in the foreign currency', function () {
    $invoice = ($this->sell)($this->ali, usd('10'), '2027-01-10', '2027-01-10', '48');
    $advance = ($this->collect)($this->ali, usd('10'), '2027-01-05', '50')->post();
    $items = $this->books->openItems();
    $items->settle($items->behind($invoice)[0], $items->behind($advance)[0]);

    $statement = $this->books->parties()->statement($this->ali, null, '2027-12-31', 'USD');
    expect($statement->closing->isZero())->toBeTrue()->and($this->books->parties()->statement($this->ali, null, '2027-12-31')->closing->isZero())->toBeTrue();
});

it('exports every column of an aging report', function () {
    $supplier = Supplier::query()->create(['name' => 'Nile Steel']);
    $this->books->documents()->invoice($supplier)->on('2027-01-10')->dueOn('2027-01-20')->line('A', '10')->issue();
    ($this->collect)($supplier, egp('4'), '2027-01-15')->post();
    $aging = $this->books->parties()->receivablesAging('2027-01-21', days: [1, 30]);

    expect($aging->jsonSerialize())->toBe([
        'currency' => 'EGP',
        'as_of' => '2027-01-21',
        'rows' => [['party_type' => Supplier::class, 'party_id' => (string) $supplier->id, 'name' => 'Nile Steel', 'not_due' => '0.00', '1-1' => '10.00', '2-30' => '0.00', '31+' => '0.00', 'unapplied' => '4.00', 'total' => '6.00']],
        'total' => '6.00',
    ])->and(explode("\n", trim($aging->toCsv())))->toBe(['party,not_due,1-1,2-30,31+,unapplied,total', '"Nile Steel",0.00,10.00,0.00,0.00,4.00,6.00']);
});

it('lists parties in the order of their keys', function () {
    $customers = array_map(fn (int $number) => Customer::query()->create(['name' => "C{$number}"]), range(1, 10));

    foreach (array_reverse($customers) as $customer) {
        ($this->sell)($customer, egp('1'), '2027-01-10', '2027-01-31');
    }

    expect(array_column(agingRows($this->books->parties()->receivablesAging('2027-01-10')), 0))->toBe(array_map(fn (Customer $customer) => (string) $customer->id, $customers));
});

it('exports every column of a statement', function () {
    $this->books->documents()->invoice($this->ali)->on('2027-01-10')->line('A', '10')->memo('January')->issue();
    $this->books->journal()->on('2027-02-05')->allowControlAccounts()->memo('Entry')->debit('accounts_receivable', egp('5'), $this->ali, description: 'Late fee', reference: 'F-9')->credit('sales_revenue', egp('5'))->post();
    $this->books->journal()->on('2027-02-06')->allowControlAccounts()->credit('accounts_receivable', egp('2'), $this->ali)->debit('sales_revenue', egp('2'))->post();
    $numbers = fn (string $from) => JournalEntry::query()->where('entry_date', '>=', $from)->orderBy('id')->pluck('number')->all();
    [$fee, $correction] = $numbers('2027-02-01');

    $statement = $this->books->parties()->statement($this->ali, '2027-02-01', '2027-02-28');
    $name = class_basename(Customer::class)." #{$this->ali->id}";

    expect($statement->jsonSerialize())->toBe([
        'party' => ['type' => Customer::class, 'id' => (string) $this->ali->id, 'name' => $name],
        'currency' => 'EGP',
        'from' => '2027-02-01',
        'to' => '2027-02-28',
        'opening' => '10.00',
        'lines' => [
            ['date' => '2027-02-05', 'entry' => $fee, 'reference' => 'F-9', 'description' => 'Late fee', 'debit' => '5.00', 'credit' => '0.00', 'balance' => '15.00'],
            ['date' => '2027-02-06', 'entry' => $correction, 'reference' => null, 'description' => null, 'debit' => '0.00', 'credit' => '2.00', 'balance' => '13.00'],
        ],
        'closing' => '13.00',
    ])->and(explode("\n", trim($statement->toCsv())))->toBe([
        'date,entry,reference,description,debit,credit,balance',
        '2027-02-01,,,"Opening balance",,,10.00',
        "2027-02-05,{$fee},F-9,\"Late fee\",5.00,0.00,15.00",
        "2027-02-06,{$correction},,,0.00,2.00,13.00",
    ]);

    $whole = $this->books->parties()->statement($this->ali, null, '2027-01-31');
    expect($whole->jsonSerialize())->toMatchArray(['from' => null, 'opening' => '0.00', 'closing' => '10.00'])
        ->and($whole->jsonSerialize()['lines'][0]['description'])->toBe('January')
        ->and(explode("\n", $whole->toCsv())[1])->toBe(',,,"Opening balance",,,0.00')
        ->and($this->books->parties()->statement($this->mona, '2027-02-01', '2027-02-28')->opening->amount())->toBe('0.00');
});

it('tells where a statement went backwards', function () {
    try {
        $this->books->parties()->statement($this->ali, '2027-02-02', '2027-02-01');
        $this->fail();
    } catch (InvalidDate $exception) {
        expect($exception->context())->toBe(['from' => '2027-02-02', 'to' => '2027-02-01']);
    }
});

it('takes what was settled off both sides, each at its own value', function () {
    $invoice = ($this->sell)($this->ali, usd('100'), '2027-01-10', '2027-01-31', '48');
    $advance = ($this->collect)($this->ali, usd('80'), '2027-01-05', '50')->post();
    $items = $this->books->openItems();
    $items->settle($items->behind($invoice)[0], $items->behind($advance)[0], usd('60'), '2027-02-10');

    $on = fn (string $day, ?string $currency = null) => agingRows($this->books->parties()->receivablesAging($day, $currency, [30]))[0];
    $id = (string) $this->ali->id;

    // 60 dollars were 2880 of the invoice and 3000 of the advance.
    expect($on('2027-02-09'))->toBe([$id, '0.00', '4800.00', '0.00', '4000.00'])
        ->and($on('2027-02-10'))->toBe([$id, '0.00', '1920.00', '0.00', '1000.00'])
        ->and($on('2027-02-09', 'USD'))->toBe([$id, '0.00', '100.00', '0.00', '80.00'])
        ->and($on('2027-02-10', 'USD'))->toBe([$id, '0.00', '40.00', '0.00', '20.00'])
        ->and($this->books->parties()->receivablesAging('2027-02-10', 'USD')->currency->code)->toBe('USD');

    // On one account they settle directly, and the difference is posted next to them.
    $invoice = ($this->sell)($this->mona, usd('100'), '2027-01-10', '2027-01-31', '48');
    $credit = $this->books->documents()->creditNote($this->mona, 'USD')->on('2027-01-10')->rate('50')->line('A', '80')->issue();
    $items->settle($items->behind($invoice)[0], $items->behind($credit)[0], usd('60'), '2027-02-10');

    expect(agingRows($this->books->parties()->receivablesAging('2027-02-10', days: [30]))[1])->toBe([(string) $this->mona->id, '0.00', '1920.00', '0.00', '1000.00']);
});

it('opens a statement with everything that came before it', function () {
    ($this->sell)($this->ali, usd('100'), '2027-01-10', '2027-01-31', '48');
    ($this->collect)($this->ali, usd('30'), '2027-01-20', '50')->settleOldest()->post();

    expect($this->books->parties()->statement($this->ali, '2027-02-01', '2027-02-28')->opening->amount())->toBe('3360.00')
        ->and((string) $this->books->parties()->statement($this->ali, '2027-02-01', '2027-02-28', 'USD')->opening)->toBe('70.00 USD')
        ->and((string) $this->books->parties()->statement($this->ali, '2027-01-20', '2027-01-20', 'USD')->opening)->toBe('100.00 USD');
});

it('prints what a line says rather than the memo of its entry', function () {
    $this->books->journal()->on('2027-02-05')->allowControlAccounts()->memo('Memo')->debit('accounts_receivable', egp('5'), $this->ali, description: 'Late fee')->credit('sales_revenue', egp('5'))->post();
    ($this->sell)($this->mona, egp('1'), '2027-02-05', '2027-02-05');

    expect($this->books->parties()->statement($this->ali, null, '2027-02-28')->toCsv())->toContain('"Late fee"')->not->toContain('Memo');
});
