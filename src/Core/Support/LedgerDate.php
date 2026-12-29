<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;

/**
 * Accounting dates are calendar days, with no time and no timezone.
 */
final class LedgerDate
{
    /**
     * A date object keeps the day it shows in its own timezone.
     */
    public static function parse(DateTimeInterface|string $date): CarbonImmutable
    {
        $day = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date;

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidDate("[{$day}] is not a valid date. Use the Y-m-d format.", ['date' => $day]);
        }

        return CarbonImmutable::parse($day, 'UTC');
    }

    public static function today(): CarbonImmutable
    {
        return self::parse(CarbonImmutable::now(config('app.timezone')));
    }
}
