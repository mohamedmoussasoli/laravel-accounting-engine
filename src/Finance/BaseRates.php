<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;

/**
 * What a currency is worth in the base currency: the rate that was given, or
 * else the stored rate of the day.
 */
final readonly class BaseRates
{
    public function __construct(private Entity $entity, private RateFinder $rates) {}

    /**
     * @param  ExchangeRate|string|null  $given  base currency units per one unit
     */
    public function of(Currency $currency, ExchangeRate|string|null $given, CarbonImmutable $date): ExchangeRate
    {
        $base = $this->entity->baseCurrency();

        if ($given !== null && $currency->is($base)) {
            throw new InvalidExchangeRate("Money in the base currency {$base->code} needs no rate.", ['currency' => $base->code]);
        }

        return match (true) {
            $given instanceof ExchangeRate => $given,
            $given !== null => ExchangeRate::of($currency, $base, $given, $date),
            default => $this->rates->find($this->entity, $currency, $base, $date),
        };
    }

    /**
     * What one currency buys of another, both valued in the base currency.
     */
    public function between(Currency $from, Currency $to, ExchangeRate|string|null $given, CarbonImmutable $date): ExchangeRate
    {
        [$ofFrom, $ofTo] = $from->is($this->entity->baseCurrency()) ? [null, $given] : [$given, null];

        return $this->of($from, $ofFrom, $date)->through($this->of($to, $ofTo, $date)->inverse());
    }
}
