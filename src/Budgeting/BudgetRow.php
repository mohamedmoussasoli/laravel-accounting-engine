<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting;

use Brick\Math\RoundingMode;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;

final readonly class BudgetRow
{
    /**
     * @param  DimensionValue|null  $value  null for the whole account
     * @param  Money  $planned  on the normal side of the account, like $actual
     */
    public function __construct(public Account $account, public ?DimensionValue $value, public Money $planned, public Money $actual) {}

    /**
     * What is left, or below zero what is too much.
     */
    public function remaining(): Money
    {
        return $this->planned->minus($this->actual);
    }

    /**
     * How much of the plan was reached, such as "87.5", or null without a plan.
     */
    public function percent(): ?string
    {
        return $this->planned->isZero()
            ? null
            : (string) $this->actual->decimal()->multipliedBy(100)->dividedBy($this->planned->decimal(), 1, RoundingMode::HalfUp);
    }
}
