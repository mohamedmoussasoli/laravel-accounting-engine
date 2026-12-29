<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;

enum DocumentKind: string
{
    /** To a customer. */
    case Invoice = 'invoice';

    /** Lowers what a customer owes. */
    case CreditNote = 'credit_note';

    /** From a supplier. */
    case Bill = 'bill';

    /** Lowers what is owed to a supplier. */
    case DebitNote = 'debit_note';

    public function isSale(): bool
    {
        return $this === self::Invoice || $this === self::CreditNote;
    }

    /**
     * Whether it takes back an earlier document.
     */
    public function isReturn(): bool
    {
        return $this === self::CreditNote || $this === self::DebitNote;
    }

    public function original(): ?self
    {
        return match ($this) {
            self::CreditNote => self::Invoice,
            self::DebitNote => self::Bill,
            default => null,
        };
    }

    /**
     * The side of the party's account.
     */
    public function partySide(): Side
    {
        return $this === self::Invoice || $this === self::DebitNote ? Side::Debit : Side::Credit;
    }

    public function partyRole(): string
    {
        return $this->isSale() ? 'accounts_receivable' : 'accounts_payable';
    }

    /**
     * Where lines go that name no account. A purchase can be anything, so it
     * has no such account.
     */
    public function lineRole(): ?string
    {
        return match ($this) {
            self::Invoice => 'sales_revenue',
            self::CreditNote => 'sales_returns',
            default => null,
        };
    }

    public function feature(): string
    {
        return $this->isSale() ? 'receivables' : 'payables';
    }
}
