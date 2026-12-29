<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * For the host application's documents.
 *
 * @mixin Model
 */
trait HasAccountingEntries
{
    /**
     * Every entry this document caused, reversals included.
     *
     * @return SourceEntries<$this>
     */
    public function accountingEntries(): SourceEntries
    {
        $entry = new JournalEntry;

        /** @var SourceEntries<$this> */
        return new SourceEntries(
            $entry->newQuery(),
            $this,
            $entry->qualifyColumn('source_type'),
            $entry->qualifyColumn('source_id'),
            $this->getKeyName(),
        );
    }
}
