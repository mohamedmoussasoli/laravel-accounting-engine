<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Tax;

use MohamedMoussaSoli\Accounting\Finance\Models\Tax;

/**
 * A tax at the rate of one day.
 */
final readonly class AppliedTax
{
    /**
     * @param  string  $percent  a decimal, such as "14" or "0.5"
     */
    public function __construct(public Tax $tax, public string $percent) {}
}
