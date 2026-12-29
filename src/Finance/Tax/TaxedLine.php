<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Tax;

use MohamedMoussaSoli\Accounting\Core\Money\Money;

final readonly class TaxedLine
{
    /**
     * @param  array<int, array{base: Money, amount: Money}>  $taxes  by the id of the tax
     */
    public function __construct(public Money $net, public array $taxes) {}

    public function tax(): Money
    {
        return array_reduce($this->taxes, fn (Money $sum, array $tax): Money => $sum->plus($tax['amount']), Money::zero($this->net->currency));
    }
}
