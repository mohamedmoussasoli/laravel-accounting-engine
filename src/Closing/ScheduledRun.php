<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

final readonly class ScheduledRun
{
    /**
     * @param  list<JournalEntry>  $entries  the drafts among them wait for a person, see waiting()
     * @param  list<ScheduledFailure>  $failures
     */
    public function __construct(public array $entries, public array $failures) {}

    /**
     * What was made, but still has to be posted or approved.
     *
     * @return list<JournalEntry>
     */
    public function waiting(): array
    {
        return array_values(array_filter($this->entries, fn (JournalEntry $entry): bool => ! $entry->isPosted()));
    }
}
