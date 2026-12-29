<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

enum LoanMovementKind: string
{
    case Opening = 'opening';
    case Interest = 'interest';
    case Payment = 'payment';
    case Rescheduling = 'rescheduling';
}
