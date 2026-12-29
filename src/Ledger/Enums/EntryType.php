<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Enums;

enum EntryType: string
{
    case Standard = 'standard';
    case Opening = 'opening';
    case Reversal = 'reversal';
    case Revaluation = 'revaluation';
    case Closing = 'closing';

    /**
     * Worked out from what the accounts already hold, so it may go wherever
     * that is, even to an account that was deactivated since.
     */
    public function followsBalances(): bool
    {
        return $this === self::Revaluation || $this === self::Closing;
    }
}
