<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Work that belongs to the same transaction as the entry, such as keeping a
 * sub-ledger. Use the JournalEntryPosted event for anything that can wait.
 */
interface PostingHook
{
    /**
     * Runs under the ledger lock, after the entry is stored. Throwing cancels
     * the entry.
     */
    public function posted(Entity $entity, JournalEntry $entry): void;
}
