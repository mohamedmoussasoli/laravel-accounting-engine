<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Consolidation;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * One account of the group, as debits less credits.
 */
final readonly class ConsolidatedRow
{
    /**
     * @param  array<array-key, Money>  $amounts  by entity code
     * @param  Money  $eliminated  what group companies have with each other
     */
    public function __construct(public Account $account, public array $amounts, public Money $eliminated, public Money $total) {}
}
