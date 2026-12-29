<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Enums;

enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Revenue = 'revenue';
    case Expense = 'expense';

    /**
     * Whether it belongs in the income statement rather than the balance sheet.
     */
    public function isProfitOrLoss(): bool
    {
        return $this === self::Revenue || $this === self::Expense;
    }

    public function normalSide(): Side
    {
        return match ($this) {
            self::Asset, self::Expense => Side::Debit,
            self::Liability, self::Equity, self::Revenue => Side::Credit,
        };
    }
}
