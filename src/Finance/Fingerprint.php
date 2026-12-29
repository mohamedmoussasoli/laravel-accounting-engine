<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;

/**
 * Recognises the same request again.
 */
final class Fingerprint
{
    /**
     * @param  array<array-key, mixed>  $parts
     */
    public static function of(array $parts): string
    {
        return hash('sha256', json_encode(self::plain($parts), JSON_THROW_ON_ERROR));
    }

    private static function plain(mixed $part): mixed
    {
        return match (true) {
            is_array($part) => array_map(self::plain(...), $part),
            $part instanceof Money => (string) $part,
            $part instanceof ExchangeRate => $part->toDecimal(),
            $part instanceof DateTimeInterface => $part->format('Y-m-d'),
            $part instanceof Model => [$part->getMorphClass(), (string) $part->getKey()],
            default => $part,
        };
    }
}
