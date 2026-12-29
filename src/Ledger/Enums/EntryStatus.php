<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Enums;

enum EntryStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Posted = 'posted';
}
