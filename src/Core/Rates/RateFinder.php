<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Rates;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\ExchangeRateProvider;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Exceptions\ExchangeRateNotFound;

/**
 * Looks for a direct rate, then its inverse, then a cross rate through the
 * pivot currency. A missing rate is always an error, never an assumed 1.
 */
final readonly class RateFinder
{
    public function __construct(private ExchangeRateProvider $provider) {}

    public function find(Entity $entity, Currency $from, Currency $to, CarbonImmutable $on, ?string $type = null): ExchangeRate
    {
        if ($from->is($to)) {
            return ExchangeRate::identity($from, $on);
        }

        $type ??= (string) config('accounting.rates.default_type');

        return $this->quote($entity, $from, $to, $on, $type)
            ?? $this->cross($entity, $from, $to, $on, $type)
            ?? throw new ExchangeRateNotFound(
                "No {$type} rate from {$from->code} to {$to->code} for {$on->format('Y-m-d')}".$this->ageLimit().'.',
                ['entity' => $entity->code, 'from' => $from->code, 'to' => $to->code, 'date' => $on->format('Y-m-d'), 'type' => $type],
            );
    }

    /**
     * Without this, a rate that is only too old looks like a missing one.
     */
    private function ageLimit(): string
    {
        $maxAge = config('accounting.rates.max_age_days');

        return $maxAge === null ? '' : " or the {$maxAge} days before it";
    }

    private function quote(Entity $entity, Currency $from, Currency $to, CarbonImmutable $on, string $type): ?ExchangeRate
    {
        $maxAge = config('accounting.rates.max_age_days');
        $notBefore = $maxAge === null ? null : $on->subDays((int) $maxAge);

        return $this->provider->find($entity, $from, $to, $type, $on, $notBefore)
            ?? $this->provider->find($entity, $to, $from, $type, $on, $notBefore)?->inverse();
    }

    private function cross(Entity $entity, Currency $from, Currency $to, CarbonImmutable $on, string $type): ?ExchangeRate
    {
        $pivot = config('accounting.rates.pivot');

        if ($pivot === null) {
            return null;
        }

        $pivot = Currency::of($pivot);

        if ($pivot->is($from) || $pivot->is($to)) {
            return null;
        }

        $first = $this->quote($entity, $from, $pivot, $on, $type);
        $second = $this->quote($entity, $pivot, $to, $on, $type);

        return $first === null || $second === null ? null : $first->through($second);
    }
}
