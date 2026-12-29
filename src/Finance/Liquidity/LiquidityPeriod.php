<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Liquidity;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

final readonly class LiquidityPeriod
{
    /**
     * @param  list<ExpectedMoney>  $expected
     */
    public function __construct(public CarbonImmutable $from, public CarbonImmutable $to, public Money $opening, public array $expected) {}

    public function in(): Money
    {
        return $this->sum(fn (Money $value): bool => $value->isPositive());
    }

    /**
     * As an amount above zero.
     */
    public function out(): Money
    {
        return $this->sum(fn (Money $value): bool => $value->isNegative())->negated();
    }

    public function closing(): Money
    {
        return $this->opening->plus($this->in())->minus($this->out());
    }

    /**
     * @param  callable(Money): bool  $counts
     */
    private function sum(callable $counts): Money
    {
        return array_reduce(
            $this->expected,
            fn (Money $sum, ExpectedMoney $money): Money => $counts($money->value) ? $sum->plus($money->value) : $sum,
            Money::zero($this->opening->currency),
        );
    }
}
