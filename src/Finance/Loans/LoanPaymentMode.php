<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

enum LoanPaymentMode: string
{
    case Installment = 'installment';
    case Early = 'early';
    case All = 'all';
}
