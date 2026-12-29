<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Also sent for a reversal, whose reversal_of_id points to the original entry.
 */
final readonly class JournalEntryPosted implements ShouldDispatchAfterCommit
{
    public function __construct(public JournalEntry $entry) {}
}
