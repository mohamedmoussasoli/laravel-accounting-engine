<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;

enum PaymentKind: string
{
    /** Money from a customer. */
    case Receipt = 'receipt';

    /** Money to a supplier. */
    case Payment = 'payment';

    /** Money back to a customer. */
    case CustomerRefund = 'customer_refund';

    /** Money back from a supplier. */
    case SupplierRefund = 'supplier_refund';

    public function isIncoming(): bool
    {
        return $this === self::Receipt || $this === self::SupplierRefund;
    }

    /**
     * The side of the items it settles.
     */
    public function settles(): Side
    {
        return $this->isIncoming() ? Side::Debit : Side::Credit;
    }

    public function feature(): string
    {
        return $this === self::Receipt || $this === self::CustomerRefund ? 'receivables' : 'payables';
    }

    /**
     * Where money goes that settles nothing yet. A refund always settles
     * something.
     */
    public function advanceRole(): ?string
    {
        return match ($this) {
            self::Receipt => 'customer_advances',
            self::Payment => 'supplier_advances',
            default => null,
        };
    }
}
