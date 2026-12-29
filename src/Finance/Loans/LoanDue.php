<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * What is still to be paid of one installment.
 */
final readonly class LoanDue
{
    public function __construct(
        public CarbonImmutable $startsOn,
        public CarbonImmutable $dueOn,
        public Money $principal,
        public Money $interest,
    ) {}

    public function total(): Money
    {
        return $this->principal->plus($this->interest);
    }
}
