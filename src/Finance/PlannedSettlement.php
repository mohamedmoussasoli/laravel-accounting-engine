<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;

/**
 * One item that a payment settles.
 */
final readonly class PlannedSettlement
{
    /**
     * @param  Money  $amount  in the currency of the item
     * @param  Money  $paying  in the currency of the payment
     * @param  Money  $carried  what the amount was worth on the item, in the base currency
     */
    public function __construct(public OpenItem $item, public Money $amount, public Money $paying, public Money $carried) {}
}
