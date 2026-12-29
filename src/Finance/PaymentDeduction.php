<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * A part of what was settled that never reached the bank, or never left it:
 * bank charges, withheld tax or a discount.
 */
final readonly class PaymentDeduction
{
    /**
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function __construct(
        public Account|string $account,
        public Money $amount,
        public ?string $description,
        public array $dimensions,
    ) {}
}
