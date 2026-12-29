<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Custody;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * One receipt that an employee handed in.
 */
final readonly class Spending
{
    /**
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function __construct(
        public Account|string $account,
        public Money $amount,
        public ?string $description,
        public array $dimensions,
        public ?Model $party,
    ) {}
}
