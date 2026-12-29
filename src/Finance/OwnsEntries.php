<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * A record that posted entries of its own. They are reversed through it, or it
 * would still claim money that the ledger no longer has.
 */
interface OwnsEntries
{
    /**
     * Whether the record still stands on the entry.
     */
    public function standsOn(JournalEntry $entry): bool;
}
