<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use Brick\Math\BigInteger;

/**
 * Debits and credits in minor units, in one currency and in the base currency.
 */
final readonly class Totals
{
    public function __construct(
        public BigInteger $debit,
        public BigInteger $credit,
        public BigInteger $baseDebit,
        public BigInteger $baseCredit,
    ) {}

    public static function zero(): self
    {
        return new self(BigInteger::zero(), BigInteger::zero(), BigInteger::zero(), BigInteger::zero());
    }

    public function plus(self $other): self
    {
        return new self(
            $this->debit->plus($other->debit),
            $this->credit->plus($other->credit),
            $this->baseDebit->plus($other->baseDebit),
            $this->baseCredit->plus($other->baseCredit),
        );
    }

    public function minus(self $other): self
    {
        return new self(
            $this->debit->minus($other->debit),
            $this->credit->minus($other->credit),
            $this->baseDebit->minus($other->baseDebit),
            $this->baseCredit->minus($other->baseCredit),
        );
    }

    /**
     * Debits minus credits.
     */
    public function net(): BigInteger
    {
        return $this->debit->minus($this->credit);
    }

    public function baseNet(): BigInteger
    {
        return $this->baseDebit->minus($this->baseCredit);
    }
}
