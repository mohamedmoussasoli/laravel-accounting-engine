<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;

/**
 * Money and the period it belongs to are not in the same month: either it was
 * paid before, or it is only due later.
 */
enum DeferralKind: string
{
    case PrepaidExpense = 'prepaid_expense';
    case DeferredRevenue = 'deferred_revenue';
    case AccruedExpense = 'accrued_expense';
    case AccruedRevenue = 'accrued_revenue';

    /**
     * The side of the expense or revenue account. The holding account gets the other.
     */
    public function side(): Side
    {
        return match ($this) {
            self::PrepaidExpense, self::AccruedExpense => Side::Debit,
            self::DeferredRevenue, self::AccruedRevenue => Side::Credit,
        };
    }

    /**
     * The role of the balance sheet account in between.
     */
    public function holdingRole(): string
    {
        return match ($this) {
            self::PrepaidExpense => AccountRoles::PREPAID_EXPENSES,
            self::DeferredRevenue => AccountRoles::DEFERRED_REVENUE,
            self::AccruedExpense => AccountRoles::ACCRUED_EXPENSES,
            self::AccruedRevenue => AccountRoles::ACCRUED_REVENUE,
        };
    }

    /**
     * What was paid already keeps the value of that day, whatever rates do.
     */
    public function hasFixedValue(): bool
    {
        return $this === self::PrepaidExpense || $this === self::DeferredRevenue;
    }
}
