<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Enums;

enum PeriodFrequency: int
{
    case Monthly = 1;
    case Quarterly = 3;

    public function months(): int
    {
        return $this->value;
    }
}
