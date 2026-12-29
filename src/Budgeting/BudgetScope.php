<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting;

/**
 * How long an amount that was not spent can still be used.
 */
enum BudgetScope: string
{
    /** Only in its own period. */
    case Period = 'period';

    /** Later in the same year. */
    case YearToDate = 'year_to_date';

    /** The whole year is one amount, which may be spent early too. */
    case Year = 'year';
}
