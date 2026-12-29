<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

final readonly class StatementLine
{
    public function __construct(public JournalLine $line, public Money $debit, public Money $credit, public Money $balance) {}
}
