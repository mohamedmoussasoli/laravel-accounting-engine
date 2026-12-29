<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting;

use MohamedMoussaSoli\Accounting\Accounting;
use MohamedMoussaSoli\Accounting\Contracts\PostingHook;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

final readonly class EnforceBudgets implements PostingHook
{
    public function __construct(private Accounting $accounting) {}

    public function posted(Entity $entity, JournalEntry $entry): void
    {
        $this->accounting->for($entity)->budgetGuard()->check($entry);
    }
}
