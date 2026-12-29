<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class StatementRow
{
    public function __construct(public Account $account, public Money $amount, public int $level = 0) {}
}
