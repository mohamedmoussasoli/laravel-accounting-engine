<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Tax;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * Splits line amounts into a net amount and taxes. All fractions are exact
 * until a tax is rounded.
 */
final readonly class TaxCalculator
{
    /**
     * @param  bool  $perDocument  round the total of each tax instead of every line; the lines then share the rounding, so they still add up to it
     */
    public function __construct(private RoundingMode $mode, private bool $perDocument) {}

    /**
     * @param  list<array{Money, list<AppliedTax>}>  $lines  amounts in one currency, with the taxes in the order they are charged
     * @param  bool  $inclusive  whether the amounts already contain the taxes
     * @return list<TaxedLine>
     */
    public function calculate(array $lines, bool $inclusive): array
    {
        /** @var array<int, array{BigRational, BigInteger}> $running what each tax came to so far, exact and rounded */
        $running = [];
        $result = [];

        foreach ($lines as [$amount, $taxes]) {
            [$parts, $factor] = $this->parts($taxes);
            $net = BigRational::of($amount->minor);
            $net = $inclusive ? $net->dividedBy($factor) : $net;
            $amounts = [];

            foreach ($taxes as $index => $applied) {
                $exact = $net->multipliedBy($parts[$index]);
                [$sum, $rounded] = $this->perDocument && isset($running[$applied->tax->id]) ? $running[$applied->tax->id] : [BigRational::zero(), BigInteger::zero()];
                $sum = $sum->plus($exact);
                $total = $sum->toScale(0, $this->mode)->toBigInteger();
                $running[$applied->tax->id] = [$sum, $total];
                $amounts[$index] = Money::ofMinor($total->minus($rounded), $amount->currency);
            }

            $result[] = $this->line($amount, $taxes, $amounts, $inclusive);
        }

        return $result;
    }

    /**
     * Every tax for a net amount of one, and what that comes to with taxes.
     *
     * @param  list<AppliedTax>  $taxes
     * @return array{list<BigRational>, BigRational}
     */
    private function parts(array $taxes): array
    {
        $base = $factor = BigRational::one();
        $parts = [];

        foreach ($taxes as $applied) {
            $parts[] = $part = $base->multipliedBy(BigRational::of($applied->percent))->dividedBy(100);
            $factor = $factor->plus($part);
            $base = $applied->tax->is_included_in_base ? $base->plus($part) : $base;
        }

        return [$parts, $factor];
    }

    /**
     * @param  list<AppliedTax>  $taxes
     * @param  array<int, Money>  $amounts
     */
    private function line(Money $amount, array $taxes, array $amounts, bool $inclusive): TaxedLine
    {
        $net = $inclusive ? array_reduce($amounts, fn (Money $left, Money $tax): Money => $left->minus($tax), $amount) : $amount;
        $base = $net;
        $result = [];

        foreach ($taxes as $index => $applied) {
            $result[$applied->tax->id] = ['base' => $base, 'amount' => $amounts[$index]];
            $base = $applied->tax->is_included_in_base ? $base->plus($amounts[$index]) : $base;
        }

        return new TaxedLine($net, $result);
    }
}
