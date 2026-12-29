<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;

it('converts between currencies with different decimals', function (string $from, string $to, string $rate, string $amount, string $result) {
    expect((string) ExchangeRate::of($from, $to, $rate, '2027-01-01')->convert(Money::of($amount, $from)))->toBe($result);
})->with([
    ['USD', 'EGP', '48.335', '100', '4833.50 EGP'],
    ['KWD', 'EGP', '156.4', '1.234', '193.00 EGP'],
    ['EGP', 'JPY', '3.1', '10.05', '31 JPY'],
    ['JPY', 'KWD', '0.002', '1500', '3.000 KWD'],
    'half up' => ['USD', 'EGP', '0.5', '0.01', '0.01 EGP'],
    'rounds to nothing' => ['IRR', 'EGP', '0.0001', '1', '0.00 EGP'],
]);

it('only converts its own source currency', function () {
    ExchangeRate::of('USD', 'EGP', '48', '2027-01-01')->convert(egp('1'));
})->throws(CurrencyMismatch::class);

it('refuses unusable rates', function (mixed $rate) {
    ExchangeRate::of('USD', 'EGP', $rate, '2027-01-01');
})->with([
    'zero' => ['0'],
    'negative' => ['-48'],
    'text' => ['abc'],
    'float' => [48.5],
    'too precise' => ['0.0000000000000000001'],
    'too large' => ['1000000000000000000'],
])->throws(InvalidExchangeRate::class);

it('inverts without rounding', function () {
    $inverse = ExchangeRate::of('USD', 'EGP', '48', '2027-01-01', 'bank')->inverse();

    // 1/48 has no exact decimal, yet the way back is exact even for a large amount.
    expect((string) $inverse->convert(egp('4800000000000')))->toBe('100000000000.00 USD')
        ->and($inverse->toDecimal())->toBe('0.020833333333333333')
        ->and($inverse->source)->toBe('inverse:bank')
        ->and($inverse->inverse()->toDecimal())->toBe('48');
});

it('chains two rates and takes the older date', function () {
    $toUsd = ExchangeRate::of('EUR', 'USD', '1.1', '2027-01-05');
    $toEgp = ExchangeRate::of('USD', 'EGP', '48', '2027-01-03');
    $cross = $toUsd->through($toEgp);

    expect((string) $cross->convert(Money::of('10', 'EUR')))->toBe('528.00 EGP')
        ->and($cross->date->format('Y-m-d'))->toBe('2027-01-03')
        ->and($cross->source)->toBe('cross:USD');

    expect(fn () => $toEgp->through($toUsd))->toThrow(CurrencyMismatch::class);
});

it('derives a rate from two amounts', function () {
    $date = CarbonImmutable::parse('2027-01-01');

    expect(ExchangeRate::implied(usd('1000'), egp('48512.37'), $date)->toDecimal())->toBe('48.51237')
        ->and(ExchangeRate::implied(usd('1000'), egp('48512.37'), $date)->source)->toBe('amount');

    expect(ExchangeRate::implied(usd('0'), egp('1'), $date)->toDecimal())->toBe('0')
        ->and(ExchangeRate::implied(usd('1'), egp('0'), $date)->toDecimal())->toBe('0');
});

it('is one for the same currency', function () {
    $rate = ExchangeRate::identity(Currency::of('EGP'), CarbonImmutable::parse('2027-01-01'));

    expect($rate->toDecimal())->toBe('1')->and($rate->convert(egp('12.34'))->amount())->toBe('12.34');
});
