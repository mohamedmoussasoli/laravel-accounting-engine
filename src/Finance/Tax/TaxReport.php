<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Tax;

use Carbon\CarbonImmutable;
use JsonSerializable;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

/**
 * The figures of a tax return. A voided document counts on the day it was
 * issued and is taken back on the day it was voided, as in the ledger.
 */
final readonly class TaxReport implements JsonSerializable
{
    /**
     * @param  list<TaxReportRow>  $rows
     */
    public function __construct(
        public Currency $currency,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $rows,
    ) {}

    public function collected(): Money
    {
        return $this->sum(fn (TaxReportRow $row): bool => $row->onSales);
    }

    public function recovered(): Money
    {
        return $this->sum(fn (TaxReportRow $row): bool => ! $row->onSales && $row->recoverable);
    }

    /**
     * What is owed to the tax authority, or negative when it owes you.
     */
    public function due(): Money
    {
        return $this->collected()->minus($this->recovered());
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'currency' => $this->currency->code,
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'rows' => array_map(fn (TaxReportRow $row): array => [
                'tax' => $row->tax->code,
                'name' => $row->tax->displayName(),
                'percent' => $row->percent,
                'on' => $row->onSales ? 'sales' : 'purchases',
                'recoverable' => $row->recoverable,
                'taxable' => $row->taxable->amount(),
                'amount' => $row->amount->amount(),
            ], $this->rows),
            'collected' => $this->collected()->amount(),
            'recovered' => $this->recovered()->amount(),
            'due' => $this->due()->amount(),
        ];
    }

    public function toCsv(): string
    {
        return Csv::write(
            ['tax', 'name', 'percent', 'on', 'recoverable', 'taxable', 'amount'],
            array_map(fn (TaxReportRow $row): array => [
                $row->tax->code, $row->tax->displayName(), $row->percent, $row->onSales ? 'sales' : 'purchases', $row->recoverable ? 'yes' : 'no', $row->taxable, $row->amount,
            ], $this->rows),
        );
    }

    /**
     * @param  callable(TaxReportRow): bool  $filter
     */
    private function sum(callable $filter): Money
    {
        return array_reduce(array_filter($this->rows, $filter), fn (Money $sum, TaxReportRow $row): Money => $sum->plus($row->amount), Money::zero($this->currency));
    }
}
