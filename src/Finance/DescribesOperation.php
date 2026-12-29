<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntry;

trait DescribesOperation
{
    private ?CarbonImmutable $date = null;

    private ?string $reference = null;

    private ?string $memo = null;

    private ?Model $source = null;

    private ?string $idempotencyKey = null;

    public function on(DateTimeInterface|string $date): self
    {
        $this->date = LedgerDate::parse($date);

        return $this;
    }

    /**
     * The number people know it by, such as the one on the bank's slip.
     */
    public function reference(?string $reference): self
    {
        $this->reference = $reference;

        return $this;
    }

    public function memo(?string $memo): self
    {
        $this->memo = $memo;

        return $this;
    }

    /**
     * Its own record in the host application.
     */
    public function source(Model $source): self
    {
        $this->source = $source;

        return $this;
    }

    /**
     * Posting twice with the same key returns the first one.
     */
    public function idempotencyKey(string $key): self
    {
        $this->idempotencyKey = $key;

        return $this;
    }

    private function operation(): Operation
    {
        return new Operation(
            $this->date ?? throw new InvalidEntry('It needs a date.'),
            $this->reference,
            $this->memo,
            $this->source,
            $this->idempotencyKey,
        );
    }
}
