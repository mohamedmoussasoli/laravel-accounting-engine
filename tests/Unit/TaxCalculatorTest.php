<?php

declare(strict_types=1);

use Brick\Math\RoundingMode;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;
use MohamedMoussaSoli\Accounting\Finance\Tax\AppliedTax;
use MohamedMoussaSoli\Accounting\Finance\Tax\TaxCalculator;
use MohamedMoussaSoli\Accounting\Finance\Tax\TaxedLine;

function tax(int $id, string $percent, bool $includedInBase = false): AppliedTax
{
    return new AppliedTax((new Tax)->forceFill(['id' => $id, 'code' => "T{$id}", 'is_included_in_base' => $includedInBase]), $percent);
}

/**
 * @return list<string> net, then every tax
 */
function taxedAmounts(TaxedLine $line): array
{
    return [$line->net->amount(), ...array_map(fn (array $tax): string => $tax['amount']->amount(), array_values($line->taxes))];
}

it('charges a tax on top of an earlier one, both ways', function (bool $perDocument) {
    $taxes = [tax(1, '10', includedInBase: true), tax(2, '14')];
    $calculator = new TaxCalculator(RoundingMode::HalfUp, $perDocument);

    [$exclusive] = $calculator->calculate([[egp('1000'), $taxes]], false);
    [$inclusive] = $calculator->calculate([[egp('1254'), $taxes]], true);

    expect(taxedAmounts($exclusive))->toBe(['1000.00', '100.00', '154.00'])
        ->and($exclusive->taxes[2]['base']->amount())->toBe('1100.00')
        ->and($exclusive->tax()->amount())->toBe('254.00')
        ->and(taxedAmounts($inclusive))->toBe(['1000.00', '100.00', '154.00'])
        ->and($inclusive->taxes[2]['base']->amount())->toBe('1100.00');
})->with([true, false]);

it('charges independent taxes on the same base', function () {
    [$line] = (new TaxCalculator(RoundingMode::HalfUp, false))->calculate([[egp('200'), [tax(1, '10'), tax(2, '14')]]], false);
    expect(taxedAmounts($line))->toBe(['200.00', '20.00', '28.00'])->and($line->taxes[2]['base']->amount())->toBe('200.00');
});

it('leaves an untaxed line alone', function (bool $inclusive) {
    [$line] = (new TaxCalculator(RoundingMode::HalfUp, false))->calculate([[egp('200'), []]], $inclusive);
    expect(taxedAmounts($line))->toBe(['200.00'])->and($line->tax()->isZero())->toBeTrue();
})->with([true, false]);

it('rounds every line or the whole document', function (bool $perDocument, array $expected) {
    // 14% of 0.25 is 0.035: three lines are 0.12 one by one, but 0.105 together.
    $lines = (new TaxCalculator(RoundingMode::HalfUp, $perDocument))->calculate(array_fill(0, 3, [egp('0.25'), [tax(1, '14')]]), false);
    expect(array_map(fn (TaxedLine $line) => $line->tax()->amount(), $lines))->toBe($expected);
})->with([[false, ['0.04', '0.04', '0.04']], [true, ['0.04', '0.03', '0.04']]]);

it('follows the rounding mode and the decimals of the currency', function () {
    $half = fn (RoundingMode $mode, string $currency, string $amount) => (new TaxCalculator($mode, false))->calculate([[Money::of($amount, $currency), [tax(1, '5')]]], false)[0]->tax()->amount();

    expect($half(RoundingMode::HalfUp, 'EGP', '0.10'))->toBe('0.01')
        ->and($half(RoundingMode::HalfEven, 'EGP', '0.10'))->toBe('0.00')
        ->and($half(RoundingMode::HalfUp, 'KWD', '0.010'))->toBe('0.001')
        ->and($half(RoundingMode::HalfUp, 'JPY', '30'))->toBe('2');
});

it('never loses a piaster', function (bool $inclusive, bool $perDocument) {
    mt_srand(7);
    $calculator = new TaxCalculator(RoundingMode::HalfUp, $perDocument);

    for ($round = 0; $round < 60; $round++) {
        $taxes = [tax(1, (string) mt_rand(1, 15), true), tax(2, '14'), tax(3, '0.5')];
        $lines = array_map(fn () => [Money::ofMinor(mt_rand(1, 99999), 'EGP'), $taxes], range(1, mt_rand(1, 8)));
        $result = $calculator->calculate($lines, $inclusive);

        foreach ($result as $index => $line) {
            $given = $lines[$index][0];
            expect($inclusive ? $line->net->plus($line->tax()) : $line->net)->toEqual($given);
        }

        if ($perDocument && ! $inclusive) {
            $net = array_sum(array_map(fn (array $line) => $line[0]->minor, $lines));
            $first = array_sum(array_map(fn (TaxedLine $line) => $line->taxes[1]['amount']->minor, $result));
            expect($first)->toBe(intdiv($net * (int) $taxes[0]->percent * 2 + 100, 200));
        }
    }
})->with([[true, true], [true, false], [false, true], [false, false]]);
