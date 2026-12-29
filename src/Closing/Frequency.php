<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;

enum Frequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    /**
     * Counted from the first day every time, so that the 31st comes back after
     * a shorter month.
     */
    public function after(CarbonImmutable $first, int $steps): CarbonImmutable
    {
        return match ($this) {
            self::Daily => $first->addDays($steps),
            self::Weekly => $first->addWeeks($steps),
            self::Monthly => $first->addMonthsNoOverflow($steps),
            self::Yearly => $first->addYearsNoOverflow($steps),
        };
    }
}
