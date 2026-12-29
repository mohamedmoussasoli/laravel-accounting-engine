<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Treasury;

enum MoneyAccountKind: string
{
    case Cash = 'cash';
    case Bank = 'bank';
}
