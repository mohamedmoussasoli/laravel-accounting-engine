<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Liquidity;

enum LiquiditySource: string
{
    case Receivables = 'receivables';
    case Payables = 'payables';
    case Cheques = 'cheques';
    case Loans = 'loans';
    /** Recurring entries that move a cash box or a bank account. */
    case Recurring = 'recurring';
}
