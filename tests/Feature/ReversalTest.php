<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Exceptions\AlreadyReversed;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

beforeEach(function () {
    $this->books = Books::open();
    $this->customer = Customer::query()->create(['name' => 'Ali']);
    $this->entry = $this->books->journal()->on('2027-01-10')->source($this->customer)
        ->debit('main_bank', usd('100'), rate: '48.335', description: 'In')
        ->credit('sales_revenue', usd('33.33'), rate: '48.335', party: $this->customer)
        ->credit('sales_revenue', usd('33.33'), rate: '48.335')
        ->credit('sales_revenue', usd('33.34'), rate: '48.335')
        ->post();
});

it('posts the exact mirror and clears every balance in every currency', function () {
    $reversal = $this->books->reverse($this->entry);

    $columns = fn (string $side, string $other) => fn (JournalLine $line) => [$line->account_id, $line->currency, $line->{$side}, $line->{$other}, $line->{"base_{$side}"}, $line->{"base_{$other}"}, $line->exchange_rate, $line->party_id, $line->description];

    expect($reversal->lines->map($columns('credit', 'debit'))->all())->toBe($this->entry->lines->map($columns('debit', 'credit'))->all())
        ->and($reversal->type)->toBe(EntryType::Reversal)
        ->and($reversal->memo)->toBe('Reversal of GEN-2027-000001')
        ->and($reversal->entry_date->format('Y-m-d'))->toBe('2027-01-10')
        ->and($reversal->reversalOf->is($this->entry))->toBeTrue()
        ->and($reversal->source->is($this->customer))->toBeTrue()
        ->and($this->entry->isReversed())->toBeTrue()
        ->and($this->entry->reversal->is($reversal))->toBeTrue()
        ->and($this->books->balance('1110')->in('USD')->isZero())->toBeTrue()
        ->and($this->books->balance('1110')->base->isZero())->toBeTrue()
        ->and($this->books->balance('5320')->base->isZero())->toBeTrue();
});

it('lands on today when the original period is closed', function () {
    $this->books->periods()->close($this->books->periods()->on('2027-01-10'));
    $this->travelTo(CarbonImmutable::parse('2027-03-05 12:00'));

    $reversal = $this->books->reverse($this->entry, memo: 'Mistake');

    expect($reversal->entry_date->format('Y-m-d'))->toBe('2027-03-05')
        ->and($reversal->period->number)->toBe(3)
        ->and($reversal->memo)->toBe('Mistake');
});

it('can stay in a soft closed period when allowed', function () {
    $this->books->periods()->softClose($this->books->periods()->on('2027-01-10'));
    $this->travelTo(CarbonImmutable::parse('2027-03-05 12:00'));

    expect($this->books->reverse($this->entry, allowSoftClosed: true)->period->number)->toBe(1);
});

it('accepts a chosen later date only', function () {
    expect(fn () => $this->books->reverse($this->entry, '2027-01-09'))->toThrow(InvalidReversal::class, 'before its own date')
        ->and($this->books->reverse($this->entry, '2027-02-01')->entry_date->format('Y-m-d'))->toBe('2027-02-01');
});

it('fails when the chosen period is closed', function () {
    $this->books->periods()->close($this->books->periods()->on('2027-02-01'));

    $this->books->reverse($this->entry, '2027-02-01');
})->throws(PeriodClosed::class);

it('works although an account was deactivated since', function () {
    $this->books->accounts()->update('1110', ['is_active' => false]);

    expect($this->books->reverse($this->entry)->isPosted())->toBeTrue();
});

it('works for control accounts', function () {
    $entry = $this->books->journal()->on('2027-01-10')->allowControlAccounts()->debit('accounts_receivable', egp('5'), party: $this->customer)->credit('sales_revenue', egp('5'))->post();

    expect($this->books->reverse($entry)->isPosted())->toBeTrue();
});

it('reverses once, and never a draft, a reversal or a foreign entry', function () {
    $reversal = $this->books->reverse($this->entry);
    $draft = $this->books->journal()->on('2027-01-10')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft();

    expect(fn () => $this->books->reverse($this->entry))->toThrow(AlreadyReversed::class)
        ->and(fn () => $this->books->reverse($reversal))->toThrow(InvalidReversal::class, 'reversal itself')
        ->and(fn () => $this->books->reverse($draft))->toThrow(InvalidReversal::class, 'not posted')
        ->and(fn () => Books::open('OTHER')->reverse($this->entry))->toThrow(EntityMismatch::class);
});

it('keeps an adjustment in the adjusting period, unless it moves', function () {
    $this->books->periods()->createYear('2028-01-01');
    $adjust = fn () => $this->books->journal()->on('2027-12-31')->adjusting()->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post();

    expect($this->books->reverse($adjust())->period->number)->toBe(13)
        ->and($this->books->reverse($adjust(), '2027-12-31')->period->number)->toBe(13)
        ->and($this->books->reverse($adjust(), '2028-01-01'))->is_adjusting->toBeFalse()->period->number->toBe(1);

    $late = $adjust();
    $this->books->periods()->close($this->books->periods()->on('2027-12-31', adjusting: true));
    $this->travelTo(CarbonImmutable::parse('2028-02-01 12:00'));

    expect($this->books->reverse($late)->entry_date->format('Y-m-d'))->toBe('2028-02-01');
});
