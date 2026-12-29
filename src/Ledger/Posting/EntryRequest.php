<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * An entry as the caller asked for it, before anything is looked up.
 */
final readonly class EntryRequest
{
    /**
     * @param  list<LineInput>  $lines
     */
    public function __construct(
        public string $journal,
        public CarbonImmutable $date,
        public array $lines,
        public ?string $memo = null,
        public EntryType $type = EntryType::Standard,
        public bool $adjusting = false,
        public ?Model $source = null,
        public ?string $idempotencyKey = null,
        public ?string $rateType = null,
        public bool $allowSoftClosed = false,
        public bool $allowControlAccounts = false,
        public ?string $sourceEvent = null,
        private ?string $givenFingerprint = null,
        public Account|string|null $balanceWith = null,
    ) {}

    /**
     * The order of the lines and the wording of the memo do not matter. What
     * was recorded from a document is recognised by the document instead.
     */
    public function fingerprint(): string
    {
        if ($this->givenFingerprint !== null) {
            return $this->givenFingerprint;
        }

        $lines = array_map(fn (LineInput $line): string => $line->fingerprint(), $this->lines);
        sort($lines);

        return hash('sha256', json_encode([
            $this->journal,
            $this->date->format('Y-m-d'),
            $this->type->value,
            $this->adjusting,
            $this->rateType,
            $this->balanceWith instanceof Account ? $this->balanceWith->id : $this->balanceWith,
            $lines,
        ], JSON_THROW_ON_ERROR));
    }
}
