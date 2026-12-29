<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Closing\RevaluedBalance;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\AlreadyReversed;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionRequired;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\FeatureDisabled;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodNotFound;
use MohamedMoussaSoli\Accounting\Finance\Banking\StatementRow;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->ali = Customer::query()->create(['name' => 'Ali']);
    $this->mona = Customer::query()->create(['name' => 'Mona']);
    $this->revaluation = $this->books->revaluation();

    $this->invoice = fn (string $amount, string $rate, ?Customer $customer = null, string $on = '2027-01-10') => $this->books->journal()->on($on)->allowControlAccounts()
        ->debit('accounts_receivable', usd($amount), $customer ?? $this->ali, rate: $rate)->credit('sales_revenue', usd($amount), rate: $rate)->post();
    $this->bank = fn (string $amount, string $rate, string $on = '2027-01-10') => $this->books->journal()->on($on)
        ->debit('main_bank', usd($amount), rate: $rate)->credit('capital', usd($amount), rate: $rate)->post();
    $this->base = fn (string $code, ?string $on = null) => $this->books->balance($code, $on)->base->amount();
});

afterEach(fn () => expect($this->books->verifier()->problems())->toBe([]));

/** @return list<string> */
function linesOf(JournalEntry $entry): array
{
    return $entry->lines()->with(['account', 'entry'])->get()
        ->map(fn (JournalLine $line) => "{$line->account->code} {$line->side()->value} {$line->money()} {$line->baseMoney()}".($line->party_id === null ? '' : " #{$line->party_id}"))->all();
}

it('follows the example of the plan down to the last pound', function () {
    $invoice = ($this->invoice)('1000', '48');
    $entry = $this->revaluation->post('2027-01-31', ['USD' => '50']);

    expect($entry->type)->toBe(EntryType::Revaluation)
        ->and($entry->memo)->toBe('Exchange rates of 2027-01-31')
        ->and(linesOf($entry))->toBe(["1201 debit 0.00 USD 2000.00 EGP #{$this->ali->id}", '4302 credit 2000.00 EGP 2000.00 EGP'])
        ->and($entry->lines()->first()->description)->toBe('1000.00 USD at 50')
        ->and($entry->reversal->entry_date->format('Y-m-d'))->toBe('2027-02-01')
        ->and(($this->base)('1201', '2027-01-31'))->toBe('50000.00')
        ->and(($this->base)('1201', '2027-02-01'))->toBe('48000.00');

    $pay = fn (string $amount, string $on, string $rate) => $this->books->payments()->receive($this->ali, usd($amount))->on($on)->through('main_bank')->rate($rate)->against($invoice)->post();
    $pay('400', '2027-02-10', '51');
    $pay('600', '2027-03-10', '47');

    $customer = $this->books->balance('1201');
    expect($customer->base->isZero())->toBeTrue()
        ->and($customer->in('USD')->isZero())->toBeTrue()
        ->and($this->books->incomeStatement('2027-01-01', '2027-01-31')->netProfit->amount())->toBe('50000.00')
        ->and($this->books->incomeStatement('2027-01-01', '2027-12-31')->netProfit->amount())->toBe('48600.00')
        ->and(($this->base)('4302'))->toBe('0.00');
});

it('separates gains from losses, party by party', function () {
    ($this->invoice)('100', '48');
    ($this->invoice)('100', '52', $this->mona);
    ($this->bank)('10', '49');
    $this->books->journal()->on('2027-01-10')->allowControlAccounts()->debit('inventory', usd('30'), rate: '49')->credit('accounts_payable', usd('30'), $this->mona, rate: '49')->post();

    expect(linesOf($this->revaluation->post('2027-01-31', ['USD' => '50'])))->toBe([
        '1110 debit 0.00 USD 10.00 EGP',
        "1201 debit 0.00 USD 200.00 EGP #{$this->ali->id}",
        "1201 credit 0.00 USD 200.00 EGP #{$this->mona->id}",
        "2101 credit 0.00 USD 30.00 EGP #{$this->mona->id}",
        '4302 credit 210.00 EGP 210.00 EGP',
        '5311 debit 230.00 EGP 230.00 EGP',
    ]);
});

it('leaves advances, stock and money in the base currency alone', function () {
    $this->books->journal()->on('2027-01-10')->allowControlAccounts()->debit('main_cash', egp('480'))->credit('customer_advances', usd('10'), $this->ali, rate: '48')->post();
    $this->books->journal()->on('2027-01-10')->debit('inventory', usd('10'), rate: '48')->credit('main_cash', egp('480'))->post();

    expect($this->revaluation->preview('2027-01-31', ['USD' => '50']))->toBe([])
        ->and($this->revaluation->post('2027-01-31', ['USD' => '50']))->toBeNull()
        ->and(JournalEntry::query()->count())->toBe(2);
});

it('posts nothing twice, and only the difference after a correction', function () {
    ($this->bank)('100', '48');
    $this->revaluation->post('2027-01-31', ['USD' => '50']);
    expect($this->revaluation->post('2027-01-31', ['USD' => '50']))->toBeNull();

    ($this->bank)('10', '49', '2027-01-20');
    expect(linesOf($this->revaluation->post('2027-01-31', ['USD' => '50'])))->toBe(['1110 debit 0.00 USD 10.00 EGP', '4302 credit 10.00 EGP 10.00 EGP'])
        ->and(linesOf($this->revaluation->post('2027-01-31', ['USD' => '47'])))->toBe(['1110 credit 0.00 USD 330.00 EGP', '5311 debit 330.00 EGP 330.00 EGP'])
        ->and(($this->base)('1110', '2027-01-31'))->toBe('5170.00')
        ->and(($this->base)('1110', '2027-02-01'))->toBe('5290.00');
});

it('starts every month from the original value again', function () {
    ($this->bank)('100', '48');
    $this->revaluation->post('2027-01-31', ['USD' => '50']);
    $this->revaluation->post('2027-02-28', ['USD' => '51']);

    expect(($this->base)('1110', '2027-02-28'))->toBe('5100.00')
        ->and($this->books->incomeStatement('2027-02-01', '2027-02-28')->netProfit->amount())->toBe('100.00')
        ->and($this->books->incomeStatement('2027-01-01', '2027-02-28')->netProfit->amount())->toBe('300.00');
});

it('clears the value that is left when the money itself is gone, without a rate', function () {
    ($this->bank)('100', '48');
    $this->books->journal()->on('2027-01-20')->debit('capital', usd('100'), rate: '51')->credit('main_bank', usd('100'), rate: '51')->post();
    [$balance] = $this->revaluation->preview('2027-01-31');
    $entry = $this->revaluation->post('2027-01-31');

    expect($balance->rate)->toBeNull()
        ->and($balance->difference()->amount())->toBe('300.00')
        ->and($entry->lines()->first()->description)->toBeNull()
        ->and(($this->base)('1110', '2027-01-31'))->toBe('0.00');
});

it('handles an overdrawn balance and a currency with other decimals', function () {
    $this->books->journal()->on('2027-01-10')->debit('inventory', usd('100'), rate: '48')->credit('main_bank', usd('100'), rate: '48')->post();
    $this->books->rates()->set('KWD', 'EGP', '160.123', '2027-01-31');
    $this->books->journal()->on('2027-01-10')->debit('petty_cash', Money::of('1.001', 'KWD'), rate: '150')->credit('capital', Money::of('1.001', 'KWD'), rate: '150')->post();

    $found = array_map(fn (RevaluedBalance $balance) => [$balance->account->code, (string) $balance->amount, (string) $balance->booked, (string) $balance->worth], $this->revaluation->preview('2027-01-31', ['USD' => '50']));

    expect($found)->toBe([['1102', '1.001 KWD', '150.15 EGP', '160.28 EGP'], ['1110', '-100.00 USD', '-4800.00 EGP', '-5000.00 EGP']]);
});

it('takes the stored rate of the type that is asked for', function () {
    ($this->bank)('100', '48');
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-31');
    $this->books->rates()->set('USD', 'EGP', '51', '2027-01-31', 'closing');
    $worth = fn (?string $type = null) => $this->revaluation->preview('2027-01-31', rateType: $type)[0]->worth->amount();

    expect($worth())->toBe('5000.00')->and($worth('closing'))->toBe('5100.00');

    config(['accounting.closing.rate_type' => 'closing']);
    expect($worth())->toBe('5100.00')->and($worth('spot'))->toBe('5000.00');
});

it('never guesses a rate', function () {
    ($this->bank)('100', '48');

    $this->revaluation->post('2027-01-31');
})->throws(ExchangeRateNotFound::class);

it('needs the day after to be open, or changes nothing', function () {
    ($this->bank)('100', '48', '2027-12-10');
    $post = fn () => $this->revaluation->post('2027-12-31', ['USD' => '50']);
    expect($post)->toThrow(PeriodNotFound::class)->and(JournalEntry::query()->count())->toBe(1);

    $next = $this->books->periods()->createYear('2028-01-01')->periods->first();
    $this->books->periods()->softClose($next);
    expect($post)->toThrow(PeriodClosed::class)->and(JournalEntry::query()->count())->toBe(1);

    $this->books->periods()->open($next);
    expect($post()->reversal->entry_date->format('Y-m-d'))->toBe('2028-01-01');
});

it('can post to a soft closed month and to the adjusting period', function () {
    $this->books->periods()->createYear('2028-01-01');
    ($this->bank)('100', '48');
    $this->books->periods()->softClose($this->books->periods()->on('2027-01-31'));
    expect(fn () => $this->revaluation->post('2027-01-31', ['USD' => '50']))->toThrow(PeriodClosed::class)
        ->and($this->revaluation->post('2027-01-31', ['USD' => '50'], allowSoftClosed: true)->isPosted())->toBeTrue();

    $entry = $this->revaluation->post('2027-12-31', ['USD' => '50'], adjusting: true);
    expect($entry->period->is_adjusting)->toBeTrue()->and($entry->reversal->period->number)->toBe(1);
});

it('asks for the cost center of the gain, not of the balance', function () {
    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'HQ', 'Head office');
    ($this->bank)('100', '48');

    foreach (['1110', '4302'] as $account) {
        $this->books->dimensions()->require($account, 'cost_center');
    }

    expect(fn () => $this->revaluation->post('2027-01-31', ['USD' => '50']))->toThrow(DimensionRequired::class, '4302')
        ->and($this->revaluation->post('2027-01-31', ['USD' => '50'], dimensions: ['cost_center' => 'HQ']))->not->toBeNull()
        ->and($this->books->incomeStatement('2027-01-01', '2027-01-31', ['cost_center', 'HQ'])->netProfit->amount())->toBe('200.00');

    $this->books->features()->disable('dimensions');
    expect(fn () => $this->revaluation->post('2027-01-31', ['USD' => '51'], dimensions: ['cost_center' => 'HQ']))->toThrow(FeatureDisabled::class);
});

it('reaches an account that was deactivated with money on it', function () {
    ($this->bank)('100', '48');
    $this->books->accounts()->update('1110', ['is_active' => false]);

    expect($this->revaluation->post('2027-01-31', ['USD' => '50']))->not->toBeNull();
});

it('changes no open item and no statement of a customer in dollars', function () {
    ($this->invoice)('100', '48');
    $this->revaluation->post('2027-01-31', ['USD' => '50']);

    expect($this->books->openItems()->of($this->ali)->sole()->open_base)->toBe(480000)
        ->and($this->books->parties()->statement($this->ali, null, '2027-12-31', 'USD')->lines)->toHaveCount(1);
});

it('is reversed once, by itself', function () {
    ($this->bank)('100', '48');

    $this->books->reverse($this->revaluation->post('2027-01-31', ['USD' => '50']));
})->throws(AlreadyReversed::class);

it('can be switched off', function () {
    ($this->bank)('100', '48');
    $this->books->features()->disable('fx_revaluation');

    expect($this->revaluation->preview('2027-01-31', ['USD' => '50']))->toHaveCount(1)
        ->and(fn () => $this->revaluation->post('2027-01-31', ['USD' => '50']))->toThrow(FeatureDisabled::class);
});

it('is no movement for a bank account and its statements', function () {
    $this->books->moneyAccounts()->openBank('main_bank', 'USD');
    ($this->bank)('100', '48');
    $this->revaluation->post('2027-01-31', ['USD' => '50']);
    $statement = $this->books->bankReconciliation()->import('main_bank', '2027-01-01', '2027-02-28', usd('0'), usd('100'), [new StatementRow('2027-01-10', usd('100'))]);
    $this->books->bankReconciliation()->autoMatch($statement);

    expect($this->books->bankReconciliation()->report($statement)->outstanding)->toBe([])
        ->and($this->books->bankReconciliation()->complete($statement)->id)->toBe($statement->id);
});

it('needs no rate for the base currency', function () {
    $this->revaluation->preview('2027-01-31', ['EGP' => '1']);
})->throws(InvalidExchangeRate::class);
