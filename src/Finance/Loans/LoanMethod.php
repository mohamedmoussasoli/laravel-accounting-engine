<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

enum LoanMethod: string
{
    /** Installments of the same amount, with less interest in every next one. */
    case Annuity = 'annuity';

    /** The same principal every time, with interest on what is left. */
    case EqualPrincipal = 'equal_principal';

    /** Interest on the way, and the whole principal at the end. */
    case Bullet = 'bullet';

    /** Interest on the whole amount until the end, however much was paid back. */
    case Flat = 'flat';

    /** As the lender wrote it down. */
    case Custom = 'custom';
}
