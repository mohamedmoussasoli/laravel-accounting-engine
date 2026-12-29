<?php

declare(strict_types=1);

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\CurrencyRepository;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidCurrency;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoney;
use MohamedMoussaSoli\Accounting\Exceptions\MoneyOverflow;
use MohamedMoussaSoli\Accounting\Exceptions\UnknownCurrency;

it('stores amounts in the minor unit of each currency', function (string $amount, string $currency, int $minor, string $shown) {
    $money = Money::of($amount, $currency);

    expect($money->minor)->toBe($minor)
        ->and($money->amount())->toBe($shown)
        ->and((string) $money)->toBe("{$shown} {$currency}");
})->with([
    'two decimals' => ['1500.5', 'EGP', 150050, '1500.50'],
    'three decimals' => ['1.234', 'KWD', 1234, '1.234'],
    'no decimals' => ['1500', 'JPY', 1500, '1500'],
    'four decimals' => ['1.2345', 'CLF', 12345, '1.2345'],
    'below one' => ['0.05', 'USD', 5, '0.05'],
    'negative' => ['-0.05', 'USD', -5, '-0.05'],
]);

it('accepts integers and big numbers', function () {
    expect(Money::of(12, 'EGP')->minor)->toBe(1200)
        ->and(Money::of(BigDecimal::of('12.34'), 'EGP')->minor)->toBe(1234);
});

it('refuses amounts it cannot hold exactly', function (mixed $amount, string $currency) {
    Money::of($amount, $currency);
})->with([
    'too many decimals' => ['1.005', 'EGP'],
    'decimals on a currency without them' => ['1.5', 'JPY'],
    'thousands separator' => ['1,500.00', 'EGP'],
    'text' => ['abc', 'EGP'],
    'empty' => ['', 'EGP'],
    'float' => [0.1, 'EGP'],
    'null' => [null, 'EGP'],
    'boolean' => [true, 'EGP'],
])->throws(InvalidMoney::class);

it('says which type was passed instead of a string', function () {
    Money::of(1.5, 'EGP');
})->throws(InvalidMoney::class, 'not as float');

it('rounds only when asked to', function () {
    expect(Money::rounded('1.005', 'EGP')->amount())->toBe('1.01')
        ->and(Money::rounded('1.005', 'EGP', RoundingMode::HalfEven)->amount())->toBe('1.00')
        ->and(Money::rounded('-1.005', 'EGP')->amount())->toBe('-1.01');

    config(['accounting.rounding' => RoundingMode::Down]);

    expect(Money::rounded('1.009', 'EGP')->amount())->toBe('1.00');
});

it('refuses amounts beyond the storage limit', function (Closure $amount) {
    $amount();
})->with([
    'parsing' => fn () => Money::of('92233720368547758.08', 'EGP'),
    'negative' => fn () => Money::of('-92233720368547758.08', 'EGP'),
    'adding' => fn () => Money::ofMinor(PHP_INT_MAX, 'EGP')->plus(Money::ofMinor(1, 'EGP')),
    'subtracting' => fn () => Money::ofMinor(-PHP_INT_MAX, 'EGP')->minus(Money::ofMinor(1, 'EGP')),
])->throws(MoneyOverflow::class);

it('holds the largest and the smallest storable amount', function () {
    expect(Money::ofMinor(PHP_INT_MAX, 'EGP')->minor)->toBe(PHP_INT_MAX)
        ->and(Money::ofMinor(-PHP_INT_MAX, 'EGP')->abs()->minor)->toBe(PHP_INT_MAX);
});

it('adds, subtracts and negates', function () {
    expect(egp('10.50')->plus(egp('0.75'))->amount())->toBe('11.25')
        ->and(egp('10.50')->minus(egp('10.75'))->amount())->toBe('-0.25')
        ->and(egp('3')->negated()->amount())->toBe('-3.00')
        ->and(egp('-3')->abs()->amount())->toBe('3.00')
        ->and(Money::zero('EGP')->isZero())->toBeTrue();
});

it('compares amounts', function () {
    expect(egp('2')->compareTo(egp('1')))->toBe(1)
        ->and(egp('1')->compareTo(egp('1')))->toBe(0)
        ->and(egp('1')->equals(egp('1.00')))->toBeTrue()
        ->and(egp('1')->equals(egp('2')))->toBeFalse()
        ->and(egp('1')->equals(usd('1')))->toBeFalse()
        ->and([egp('1')->isPositive(), egp('0')->isPositive(), egp('-1')->isPositive()])->toBe([true, false, false])
        ->and([egp('1')->isNegative(), egp('0')->isNegative(), egp('-1')->isNegative()])->toBe([false, false, true]);
});

it('never mixes currencies', function (Closure $operation) {
    $operation();
})->with([
    'plus' => fn () => egp('1')->plus(usd('1')),
    'minus' => fn () => egp('1')->minus(usd('1')),
    'compare' => fn () => egp('1')->compareTo(usd('1')),
])->throws(CurrencyMismatch::class);

it('allocates without losing a minor unit', function (string $amount, array $ratios, array $shares) {
    $result = egp($amount)->allocate($ratios);

    expect(array_map(fn (Money $share) => $share->amount(), $result))->toBe($shares);
})->with([
    'equal thirds' => ['100', [1, 1, 1], ['33.34', '33.33', '33.33']],
    'largest fraction first' => ['0.05', [3, 7], ['0.02', '0.03']],
    'remainder to the larger fraction' => ['1.00', ['1', '2'], ['0.33', '0.67']],
    'negative amount' => ['-100', [1, 1, 1], ['-33.34', '-33.33', '-33.33']],
    'percentages' => ['10', ['33.3', '66.7'], ['3.33', '6.67']],
    'a zero ratio gets nothing' => ['0.01', [0, 1], ['0.00', '0.01']],
    'keys are kept' => ['3', ['a' => 1, 'b' => 2], ['a' => '1.00', 'b' => '2.00']],
    'zero amount' => ['0', [1, 2], ['0.00', '0.00']],
]);

it('refuses unusable ratios', function (array $ratios) {
    egp('1')->allocate($ratios);
})->with([
    'none' => [[]],
    'all zero' => [[0, 0]],
    'negative' => [[2, -1]],
    'text' => [['half']],
])->throws(InvalidMoney::class);

it('splits evenly', function () {
    expect(array_map(fn (Money $part) => $part->minor, egp('0.10')->split(3)))->toBe([4, 3, 3])
        ->and(array_map(fn (Money $part) => $part->minor, egp('0.10')->split(1)))->toBe([10]);

    expect(fn () => egp('1')->split(0))->toThrow(InvalidMoney::class);
});

it('serializes to JSON', function () {
    expect(json_encode(egp('1500')))->toBe('{"amount":"1500.00","currency":"EGP"}');
});

it('looks currencies up by code in any case', function () {
    expect(Currency::of('egp')->code)->toBe('EGP')
        ->and(Currency::of(Currency::of('KWD'))->minorUnits)->toBe(3)
        ->and((string) Currency::of('USD'))->toBe('USD');

    expect(fn () => Currency::of('XXX'))->toThrow(UnknownCurrency::class);
});

it('supports custom currencies and overrides', function () {
    $repository = new CurrencyRepository(['PTS' => 0, 'BTC' => 8, 'IQD' => 0]);

    expect($repository->get('PTS')->minorUnits)->toBe(0)
        ->and($repository->get('BTC')->minorUnits)->toBe(8)
        ->and($repository->get('IQD')->minorUnits)->toBe(0)
        ->and($repository->get('EGP')->minorUnits)->toBe(2);
});

it('refuses malformed currencies', function (string $code, int $minorUnits) {
    new Currency($code, $minorUnits);
})->with([
    'lower case' => ['egp', 2],
    'too short' => ['EG', 2],
    'too long' => ['ABCDEFGHIJK', 2],
    'digit first' => ['1AB', 2],
    'trailing newline' => ["EGP\n", 2],
    'negative decimals' => ['EGP', -1],
    'too many decimals' => ['EGP', 9],
])->throws(InvalidCurrency::class);
