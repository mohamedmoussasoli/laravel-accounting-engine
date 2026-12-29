<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Tax\TaxedLine;

final readonly class CalculatedLine
{
    /**
     * @param  Money  $discount  its own discount and its share of the document's
     */
    public function __construct(
        public DocumentLineInput $input,
        public Money $discount,
        public TaxedLine $amounts,
    ) {}

    public function total(): Money
    {
        return $this->amounts->net->plus($this->amounts->tax());
    }
}
