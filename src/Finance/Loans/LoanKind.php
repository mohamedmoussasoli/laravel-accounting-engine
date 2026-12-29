<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;

enum LoanKind: string
{
    /** From a bank, for example. */
    case Borrowed = 'borrowed';

    /** To a sister company, for example. */
    case Lent = 'lent';

    /**
     * The side on which the principal grows.
     */
    public function side(): Side
    {
        return $this === self::Borrowed ? Side::Credit : Side::Debit;
    }

    public function principalRole(): string
    {
        return $this === self::Borrowed ? AccountRoles::LOANS_PAYABLE : AccountRoles::LOANS_RECEIVABLE;
    }

    /**
     * Where interest waits that was earned but not paid yet.
     */
    public function accruedRole(): string
    {
        return $this === self::Borrowed ? AccountRoles::ACCRUED_EXPENSES : AccountRoles::ACCRUED_REVENUE;
    }

    public function interestRole(): string
    {
        return $this === self::Borrowed ? AccountRoles::INTEREST_EXPENSE : AccountRoles::INTEREST_INCOME;
    }
}
