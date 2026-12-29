<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class DocumentLineInput
{
    /**
     * @param  Money|string|null  $discount  an amount, or a percentage such as "10%"
     * @param  list<Tax|string>  $taxes  in the order they are charged
     * @param  array<string, string|array<string, int|string>>  $dimensions
     * @param  array<string, string>  $context
     */
    public function __construct(
        public string $description,
        public string $unitPrice,
        public string $quantity,
        public Account|string|null $account,
        public Money|string|null $discount,
        public array $taxes,
        public array $dimensions,
        public array $context,
    ) {}
}
