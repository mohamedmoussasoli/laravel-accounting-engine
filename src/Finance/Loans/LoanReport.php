<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

final readonly class LoanReport implements Report
{
    /**
     * @param  list<LoanReportRow>  $rows
     */
    public function __construct(public CarbonImmutable $on, public array $rows) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'on' => $this->on->format('Y-m-d'),
            'rows' => array_map(fn (LoanReportRow $row): array => [
                'number' => $row->loan->number,
                'name' => $row->loan->name,
                'kind' => $row->loan->kind->value,
                'currency' => $row->loan->currency,
                'principal' => $row->state->principal->amount(),
                'within_a_year' => $row->current()->amount(),
                'accrued_interest' => $row->state->accrued->amount(),
                'overdue' => $row->overdue()->amount(),
                'next_due_on' => $row->nextDueOn()?->format('Y-m-d'),
            ], $this->rows),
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
            ['number', 'name', 'kind', 'currency', 'principal', 'within_a_year', 'accrued_interest', 'overdue', 'next_due_on'],
            array_map(fn (LoanReportRow $row): array => [
                $row->loan->number, $row->loan->name, $row->loan->kind->value, $row->loan->currency,
                $row->state->principal, $row->current(), $row->state->accrued, $row->overdue(), $row->nextDueOn()?->format('Y-m-d'),
            ], $this->rows),
        );
    }
}
