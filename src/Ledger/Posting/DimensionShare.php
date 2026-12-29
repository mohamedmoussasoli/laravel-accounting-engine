<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;

/**
 * How much of a line goes to one dimension value.
 */
final readonly class DimensionShare
{
    public function __construct(
        public int $dimensionId,
        public int $valueId,
        public Money $money,
        public Money $base,
    ) {}

    public static function stored(LineDimension $share, Money $money, Money $base): self
    {
        return new self(
            $share->dimension_id,
            $share->value_id,
            Money::ofMinor($share->amount, $money->currency),
            Money::ofMinor($share->base_amount, $base->currency),
        );
    }

    /**
     * @return array{line_id: int, dimension_id: int, value_id: int, amount: int, base_amount: int}
     */
    public function toRow(int $lineId): array
    {
        return [
            'line_id' => $lineId,
            'dimension_id' => $this->dimensionId,
            'value_id' => $this->valueId,
            'amount' => $this->money->minor,
            'base_amount' => $this->base->minor,
        ];
    }
}
