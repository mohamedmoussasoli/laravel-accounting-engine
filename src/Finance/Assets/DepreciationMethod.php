<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

enum DepreciationMethod: string
{
    /** The same amount for every month. */
    case StraightLine = 'straight_line';

    /**
     * A yearly percentage of what is left, until spreading the rest evenly over
     * the remaining life is faster.
     */
    case DecliningBalance = 'declining_balance';

    /** By what it produced, as told to Assets::produce(). */
    case Units = 'units';

    /** Such as land. */
    case None = 'none';

    public function followsTime(): bool
    {
        return $this === self::StraightLine || $this === self::DecliningBalance;
    }
}
