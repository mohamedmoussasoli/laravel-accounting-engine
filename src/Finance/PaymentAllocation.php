<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * What a payment is meant to settle.
 */
final readonly class PaymentAllocation
{
    /**
     * @param  Model  $target  an open item, a journal entry, or a document that has entries
     * @param  Money|null  $amount  in the currency of the target
     * @param  Money|null  $paying  the part of the payment it takes, when that is in another currency
     */
    public function __construct(public Model $target, public ?Money $amount, public ?Money $paying) {}
}
