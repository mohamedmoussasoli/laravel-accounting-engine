<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting;

/**
 * What happens to an entry that goes over the budget.
 */
enum BudgetControl: string
{
    /** Nothing. The budget is only there to compare with. */
    case Report = 'report';

    /** It is posted, and the BudgetOverrun event tells about it. */
    case Warn = 'warn';

    case Block = 'block';
}
