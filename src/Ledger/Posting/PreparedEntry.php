<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Journal;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Everything the ledger writer needs, with nothing left to look up but the
 * state that has to be read under the ledger lock.
 */
final readonly class PreparedEntry
{
    /**
     * @param  list<PreparedLine>  $lines
     */
    public function __construct(
        public Entity $entity,
        public Journal $journal,
        public CarbonImmutable $date,
        public array $lines,
        public ?string $memo,
        public EntryType $type,
        public bool $adjusting,
        public ?string $sourceType = null,
        public ?string $sourceId = null,
        public ?string $idempotencyKey = null,
        public ?string $fingerprint = null,
        public bool $allowSoftClosed = false,
        public bool $allowControlAccounts = false,
        public ?JournalEntry $reversalOf = null,
        public ?string $sourceEvent = null,
    ) {}
}
