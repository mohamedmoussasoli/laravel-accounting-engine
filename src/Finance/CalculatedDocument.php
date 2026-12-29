<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Tax\AppliedTax;

final readonly class CalculatedDocument
{
    /**
     * @param  non-empty-list<CalculatedLine>  $lines
     * @param  array<int, array{applied: AppliedTax, taxable: Money, amount: Money}>  $taxes  by the id of the tax
     */
    public function __construct(
        public array $lines,
        public array $taxes,
        public Money $net,
        public Money $tax,
        public Money $total,
    ) {}
}
