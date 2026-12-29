<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Tax;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;

/**
 * What was charged at one rate, in the base currency.
 */
final readonly class TaxReportRow
{
    /**
     * @param  bool  $onSales  otherwise on purchases
     * @param  bool  $recoverable  false when the tax went into the cost of a purchase
     */
    public function __construct(
        public Tax $tax,
        public string $percent,
        public bool $onSales,
        public bool $recoverable,
        public Money $taxable,
        public Money $amount,
    ) {}
}
