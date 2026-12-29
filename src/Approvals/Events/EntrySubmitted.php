<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Approvals\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

final readonly class EntrySubmitted implements ShouldDispatchAfterCommit
{
    public function __construct(public JournalEntry $entry) {}
}
