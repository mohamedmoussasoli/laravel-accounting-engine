<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What every numbered operation of the treasury carries.
 */
final readonly class Operation
{
    public function __construct(
        public CarbonImmutable $date,
        public ?string $reference = null,
        public ?string $memo = null,
        public ?Model $source = null,
        public ?string $idempotencyKey = null,
    ) {}

    public function memoFor(string $number): string
    {
        return $this->memo ?? $number.($this->reference === null ? '' : " ({$this->reference})");
    }

    /**
     * @return array<string, string|null>
     */
    public function columns(string $fingerprint): array
    {
        return [
            'reference' => $this->reference,
            'memo' => $this->memo,
            'source_type' => $this->source?->getMorphClass(),
            'source_id' => $this->source === null ? null : (string) $this->source->getKey(),
            'idempotency_key' => $this->idempotencyKey,
            'fingerprint' => $this->idempotencyKey === null ? null : $fingerprint,
        ];
    }
}
