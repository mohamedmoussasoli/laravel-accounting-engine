<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Approvals\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

final readonly class EntryRejected implements ShouldDispatchAfterCommit
{
    /**
     * @param  string|null  $submittedBy  who may want to know
     */
    public function __construct(public JournalEntry $entry, public string $reason, public ?string $submittedBy) {}
}
