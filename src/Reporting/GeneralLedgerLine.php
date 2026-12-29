<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

final readonly class GeneralLedgerLine
{
    public function __construct(
        public JournalLine $line,
        public Money $debit,
        public Money $credit,
        public Money $balance,
    ) {}
}
