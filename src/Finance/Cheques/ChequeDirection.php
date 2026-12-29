<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Cheques;

enum ChequeDirection: string
{
    /** Written to us. */
    case Incoming = 'incoming';

    /** Written by us. */
    case Outgoing = 'outgoing';

    /**
     * The role of the account that holds it until it is paid.
     */
    public function role(): string
    {
        return $this === self::Incoming ? 'notes_receivable' : 'notes_payable';
    }

    /**
     * Where a cheque of this direction begins.
     */
    public function start(): ChequeStatus
    {
        return $this === self::Incoming ? ChequeStatus::Received : ChequeStatus::Issued;
    }
}
