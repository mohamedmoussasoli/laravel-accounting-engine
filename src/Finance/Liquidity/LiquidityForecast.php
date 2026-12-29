<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Liquidity;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

/**
 * How much money there will be if everybody pays on time. What is overdue is
 * expected in the first period.
 */
final readonly class LiquidityForecast implements Report
{
    /**
     * @param  Money  $opening  in all cash boxes and bank accounts
     * @param  list<LiquidityPeriod>  $periods
     */
    public function __construct(public Currency $currency, public CarbonImmutable $on, public Money $opening, public array $periods) {}

    /**
     * The first period that ends without money, if there is one.
     */
    public function shortage(): ?LiquidityPeriod
    {
        foreach ($this->periods as $period) {
            if ($period->closing()->isNegative()) {
                return $period;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency->code,
            'on' => $this->on->format('Y-m-d'),
            'opening' => $this->opening->amount(),
            'periods' => array_map(fn (LiquidityPeriod $period): array => [
                'from' => $period->from->format('Y-m-d'),
                'to' => $period->to->format('Y-m-d'),
                'in' => $period->in()->amount(),
                'out' => $period->out()->amount(),
                'closing' => $period->closing()->amount(),
                'expected' => array_map(fn (ExpectedMoney $money): array => [
                    'source' => $money->source->value,
                    'name' => $money->name,
                    'due_on' => $money->dueOn->format('Y-m-d'),
                    'amount' => $money->money->amount(),
                    'currency' => $money->money->currency->code,
                    'value' => $money->value->amount(),
                ], $period->expected),
            ], $this->periods),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toCsv(): string
    {
        return Csv::write(['from', 'to', 'opening', 'in', 'out', 'closing'], array_map(
            fn (LiquidityPeriod $period): array => [$period->from->format('Y-m-d'), $period->to->format('Y-m-d'), $period->opening, $period->in(), $period->out(), $period->closing()],
            $this->periods,
        ));
    }
}
