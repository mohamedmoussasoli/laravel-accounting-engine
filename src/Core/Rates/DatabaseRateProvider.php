<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Rates;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\ExchangeRateProvider;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\ExchangeRateRecord;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;

/**
 * An entity's own rate wins over a shared one, even when the shared is newer.
 */
final class DatabaseRateProvider implements ExchangeRateProvider
{
    public function find(
        Entity $entity,
        Currency $from,
        Currency $to,
        string $type,
        CarbonImmutable $on,
        ?CarbonImmutable $notBefore,
    ): ?ExchangeRate {
        $record = ExchangeRateRecord::query()
            ->whereIn('entity_id', [$entity->id, ExchangeRateRecord::SHARED])
            ->where('from_currency', $from->code)
            ->where('to_currency', $to->code)
            ->where('type', $type)
            ->where('effective_on', '<=', $on->format('Y-m-d'))
            ->when($notBefore, fn ($query) => $query->where('effective_on', '>=', $notBefore?->format('Y-m-d')))
            ->orderByDesc('entity_id')
            ->orderByDesc('effective_on')
            ->first();

        return $record === null
            ? null
            : ExchangeRate::of($from, $to, $record->rate, $record->effective_on, $record->source);
    }
}
