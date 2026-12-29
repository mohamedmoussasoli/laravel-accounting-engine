<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Approvals;

use MohamedMoussaSoli\Accounting\Accounting;
use MohamedMoussaSoli\Accounting\Contracts\PostingHook;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Stops what still needs approval, whichever way it is posted.
 */
final readonly class RequireApproval implements PostingHook
{
    public function __construct(private Accounting $accounting) {}

    public function posted(Entity $entity, JournalEntry $entry): void
    {
        $this->accounting->for($entity)->approvals()->check($entry);
    }
}
