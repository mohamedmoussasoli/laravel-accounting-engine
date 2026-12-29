<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;

final readonly class DimensionSummaryRow
{
    public Money $profit;

    public function __construct(
        public ?DimensionValue $value,
        public Money $revenue,
        public Money $expense,
        public int $level = 0,
    ) {
        $this->profit = $revenue->minus($expense);
    }

    public function isZero(): bool
    {
        return $this->revenue->isZero() && $this->expense->isZero();
    }

    /**
     * @return array{revenue: Money, expense: Money, profit: Money}
     */
    public function amounts(): array
    {
        return ['revenue' => $this->revenue, 'expense' => $this->expense, 'profit' => $this->profit];
    }
}
