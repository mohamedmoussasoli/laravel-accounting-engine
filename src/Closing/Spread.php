<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;

enum Spread: string
{
    /** The same amount for every month, counted from the first day. */
    case Monthly = 'monthly';

    /** Every calendar month gets its share of the days. */
    case Daily = 'daily';

    /**
     * The last day of every part, with its weight.
     *
     * @return non-empty-list<array{CarbonImmutable, int}>
     */
    public function parts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $parts = [];
        $start = $from;

        do {
            $end = $this === self::Monthly
                ? $from->addMonthsNoOverflow(count($parts) + 1)->subDay()
                : $start->endOfMonth()->startOfDay()->min($to);
            $parts[] = [$end, $this === self::Monthly ? 1 : (int) $start->diffInDays($end) + 1];
            $start = $end->addDay();
        } while ($end->isBefore($to));

        return $parts;
    }
}
