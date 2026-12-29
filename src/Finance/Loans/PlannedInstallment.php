<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

final readonly class PlannedInstallment
{
    public function __construct(
        public CarbonImmutable $startsOn,
        public CarbonImmutable $dueOn,
        public Money $principal,
        public Money $interest,
    ) {}
}
