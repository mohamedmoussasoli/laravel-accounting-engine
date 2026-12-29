<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Dimension;

/**
 * Revenue, costs and profit of every value of a dimension, such as a cost
 * center. What was posted without one is a row of its own, so the total is
 * always the profit of the entity.
 */
final readonly class DimensionSummary implements Report
{
    /**
     * @param  list<DimensionSummaryRow>  $rows
     */
    public function __construct(
        public Dimension $dimension,
        public Currency $currency,
        public ?CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $rows,
        public DimensionSummaryRow $unassigned,
        public DimensionSummaryRow $total,
    ) {}

    public function row(string $valueCode): ?DimensionSummaryRow
    {
        foreach ($this->rows as $row) {
            if ($row->value?->code === $valueCode) {
                return $row;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        $amounts = fn (DimensionSummaryRow $row): array => array_map(fn (Money $money): string => $money->amount(), $row->amounts());

        return [
            'dimension' => $this->dimension->code,
            'currency' => $this->currency->code,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'rows' => array_map(fn (DimensionSummaryRow $row): array => [
                'code' => $row->value?->code,
                'name' => $row->value?->displayName(),
                'level' => $row->level,
                'is_group' => $row->value?->is_group,
            ] + $amounts($row), $this->rows),
            'unassigned' => $amounts($this->unassigned),
            'total' => $amounts($this->total),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toCsv(): string
    {
        return Csv::write(['code', 'name', 'revenue', 'expense', 'profit'], [
            ...array_map(fn (DimensionSummaryRow $row): array => [$row->value?->code, $row->value?->displayName(), ...$row->amounts()], $this->rows),
            ['', 'Unassigned', ...$this->unassigned->amounts()],
            ['', 'Total', ...$this->total->amounts()],
        ]);
    }
}
