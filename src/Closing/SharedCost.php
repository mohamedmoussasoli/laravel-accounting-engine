<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;

/**
 * What an allocation still has to take away from one account and place.
 */
final readonly class SharedCost
{
    /**
     * @param  DimensionValue|null  $value  null for costs without a value
     * @param  Money  $amount  debits less credits, so below zero for a revenue
     */
    public function __construct(public Account $account, public ?DimensionValue $value, public Money $amount) {}
}
