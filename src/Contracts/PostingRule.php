<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Linking\PostingData;

/**
 * A rule in code, for events that a table of roles and amounts cannot describe.
 */
interface PostingRule
{
    /**
     * Adds the lines. The date, source and everything else is already set.
     */
    public function apply(PostingData $data, JournalBuilder $entry): void;
}
