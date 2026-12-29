<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * What one party owes, or is owed, in one currency.
 */
final readonly class AgingRow
{
    /**
     * @param  list<Money>  $buckets  not due yet first, then by how long it is overdue
     * @param  Money  $unapplied  payments and credits that settle nothing yet
     */
    public function __construct(public Party $party, public array $buckets, public Money $unapplied) {}

    public function total(): Money
    {
        return array_reduce($this->buckets, fn (Money $sum, Money $bucket): Money => $sum->plus($bucket), $this->unapplied->negated());
    }

    /**
     * @param  int|null  $bucket  the unapplied amount when null
     */
    public function add(?int $bucket, Money $amount): self
    {
        if ($bucket === null) {
            return new self($this->party, $this->buckets, $this->unapplied->plus($amount));
        }

        return new self($this->party, array_values(array_replace($this->buckets, [$bucket => $this->buckets[$bucket]->plus($amount)])), $this->unapplied);
    }
}
