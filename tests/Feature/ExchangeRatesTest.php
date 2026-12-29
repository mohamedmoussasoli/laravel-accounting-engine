<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Models\ExchangeRateRecord;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;
use MohamedMoussaSoli\Accounting\Facades\Accounting;

beforeEach(function () {
    $this->rates = Accounting::createEntity('ACME', 'Acme', 'EGP')->rates();
});

it('uses the rate of the day, or the latest one before it', function () {
    $this->rates->set('USD', 'EGP', '48', '2027-01-01');
    $this->rates->set('USD', 'EGP', '49.123456789012', '2027-01-03');

    expect($this->rates->find('USD', 'EGP', '2027-01-01')->toDecimal())->toBe('48')
        ->and($this->rates->find('USD', 'EGP', '2027-01-02')->toDecimal())->toBe('48')
        ->and($this->rates->find('USD', 'EGP', '2027-01-03')->toDecimal())->toBe('49.123456789012')
        ->and($this->rates->find('USD', 'EGP', '2027-01-05')->date->format('Y-m-d'))->toBe('2027-01-03');
});

it('never uses a later or an outdated rate', function () {
    $this->rates->set('USD', 'EGP', '48', '2027-01-10');

    expect(fn () => $this->rates->find('USD', 'EGP', '2027-01-09'))->toThrow(ExchangeRateNotFound::class)
        ->and($this->rates->find('USD', 'EGP', '2027-01-17')->toDecimal())->toBe('48')
        ->and(fn () => $this->rates->find('USD', 'EGP', '2027-01-18'))->toThrow(ExchangeRateNotFound::class, 'No spot rate from USD to EGP for 2027-01-18 or the 7 days before it.');

    config(['accounting.rates.max_age_days' => null]);
    expect($this->rates->find('USD', 'EGP', '2029-01-01')->toDecimal())->toBe('48');

    config(['accounting.rates.max_age_days' => 0]);
    expect(fn () => $this->rates->find('USD', 'EGP', '2027-01-11'))->toThrow(ExchangeRateNotFound::class);
});

it('keeps rate types apart', function () {
    $this->rates->set('USD', 'EGP', '48', '2027-01-01');
    $this->rates->set('USD', 'EGP', '50', '2027-01-01', type: 'closing');

    expect($this->rates->find('USD', 'EGP', '2027-01-01')->toDecimal())->toBe('48')
        ->and($this->rates->find('USD', 'EGP', '2027-01-01', 'closing')->toDecimal())->toBe('50')
        ->and(fn () => $this->rates->find('USD', 'EGP', '2027-01-01', 'average'))->toThrow(ExchangeRateNotFound::class);
});

it('prefers a direct rate, then the inverse, then the pivot', function () {
    config(['accounting.rates.pivot' => 'USD']);

    $this->rates->set('EUR', 'USD', '1.1', '2027-01-01');
    $this->rates->set('EGP', 'USD', '0.02', '2027-01-01');
    expect($this->rates->find('EUR', 'EGP', '2027-01-01'))->toDecimal()->toBe('55')->source->toBe('cross:USD');

    $this->rates->set('EGP', 'EUR', '0.02', '2027-01-01');
    expect($this->rates->find('EUR', 'EGP', '2027-01-01'))->toDecimal()->toBe('50')->source->toBe('inverse:manual');

    $this->rates->set('EUR', 'EGP', '53', '2027-01-01', source: 'cbe');
    expect($this->rates->find('EUR', 'EGP', '2027-01-01'))->toDecimal()->toBe('53')->source->toBe('cbe');
});

it('does not guess when part of a cross rate is missing', function (?string $pivot, string $from) {
    config(['accounting.rates.pivot' => $pivot]);
    $this->rates->set('EUR', 'USD', '1.1', '2027-01-01');

    $this->rates->find($from, 'EGP', '2027-01-01');
})->with([
    'no pivot' => [null, 'EUR'],
    'second half missing' => ['USD', 'EUR'],
    'first half missing' => ['USD', 'GBP'],
    'pivot is the source' => ['USD', 'USD'],
    'pivot is the target' => ['EGP', 'EUR'],
])->throws(ExchangeRateNotFound::class);

it('returns one for the same currency without a stored rate', function () {
    expect($this->rates->find('EGP', 'EGP', '2027-01-01')->toDecimal())->toBe('1');
});

it('corrects a rate in place and audits both', function () {
    $this->rates->set('USD', 'EGP', '48', '2027-01-01');
    $this->rates->set('USD', 'EGP', '48.5', '2027-01-01');

    expect(ExchangeRateRecord::query()->count())->toBe(1)
        ->and($this->rates->find('USD', 'EGP', '2027-01-01')->toDecimal())->toBe('48.5')
        ->and(AuditEvent::query()->where('event', 'exchange_rate.set')->pluck('payload')->pluck('rate')->all())->toBe(['48', '48.5']);
});

it('shares a rate, unless an entity has its own', function () {
    $other = Accounting::createEntity('OTHER', 'Other', 'EGP')->rates();

    $this->rates->set('USD', 'EGP', '48', '2027-01-03', shared: true);
    expect($other->find('USD', 'EGP', '2027-01-03')->toDecimal())->toBe('48');

    $other->set('USD', 'EGP', '47', '2027-01-01');
    expect($other->find('USD', 'EGP', '2027-01-03')->toDecimal())->toBe('47')
        ->and($this->rates->find('USD', 'EGP', '2027-01-03')->toDecimal())->toBe('48')
        ->and(fn () => $this->rates->find('USD', 'EGP', '2027-01-01'))->toThrow(ExchangeRateNotFound::class);
});

it('refuses a rate between a currency and itself', function () {
    $this->rates->set('EGP', 'EGP', '1', '2027-01-01');
})->throws(InvalidExchangeRate::class);
