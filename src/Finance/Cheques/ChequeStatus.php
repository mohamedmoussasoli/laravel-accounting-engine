<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Cheques;

enum ChequeStatus: string
{
    /** Received and still in hand. */
    case Received = 'received';

    /** At the bank for collection. */
    case Deposited = 'deposited';

    /** Turned into money. */
    case Collected = 'collected';

    /** Passed on to a supplier. */
    case Endorsed = 'endorsed';

    /** Given back to whoever wrote it. */
    case Returned = 'returned';

    /** Written by us and not yet paid by the bank. */
    case Issued = 'issued';

    /** Paid by our bank. */
    case Cleared = 'cleared';

    /** Taken back by us before it was paid. */
    case Cancelled = 'cancelled';

    /** Refused by the bank. */
    case Bounced = 'bounced';

    /**
     * Those whose money still has to move.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Received, self::Deposited, self::Issued];
    }
}
