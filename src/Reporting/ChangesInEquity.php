<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * Profit is with the retained earnings, whether the year is closed or not.
 */
final readonly class ChangesInEquity implements Report
{
    /**
     * @param  list<ChangesInEquityRow>  $rows
     */
    public function __construct(public Currency $currency, public CarbonImmutable $from, public CarbonImmutable $to, public array $rows) {}

    public function total(): ChangesInEquityRow
    {
        $zero = Money::zero($this->currency);

        return array_reduce($this->rows, fn (ChangesInEquityRow $sum, ChangesInEquityRow $row): ChangesInEquityRow => $sum->plus($row), new ChangesInEquityRow(null, $zero, $zero, $zero));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $amounts = fn (ChangesInEquityRow $row): array => [
            'opening' => $row->opening->amount(),
            'profit' => $row->profit->amount(),
            'other' => $row->other()->amount(),
            'closing' => $row->closing->amount(),
        ];

        return [
            'currency' => $this->currency->code,
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'rows' => array_map(fn (ChangesInEquityRow $row): array => ['code' => $row->account?->code, 'name' => $row->account?->displayName()] + $amounts($row), $this->rows),
            'total' => $amounts($this->total()),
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
        return Csv::write(
            ['code', 'name', 'opening', 'profit', 'other', 'closing'],
            array_map(
                fn (ChangesInEquityRow $row): array => [$row->account?->code, $row->account?->displayName() ?? 'Total', $row->opening, $row->profit, $row->other(), $row->closing],
                [...$this->rows, $this->total()],
            ),
        );
    }
}
