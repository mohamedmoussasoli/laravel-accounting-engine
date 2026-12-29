<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Budgeting\Models\Budget;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

/**
 * What was planned and what happened, for every line of a budget. Lines can
 * overlap, such as a group and an account below it, so there is no total.
 */
final readonly class BudgetReport implements Report
{
    /**
     * @param  list<BudgetRow>  $rows
     */
    public function __construct(
        public Budget $budget,
        public Currency $currency,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $rows,
    ) {}

    /**
     * @param  string|null  $valueCode  a dimension value, or null for the line of the whole account
     */
    public function row(string $accountCode, ?string $valueCode = null): ?BudgetRow
    {
        foreach ($this->rows as $row) {
            if ($row->account->code === $accountCode && $row->value?->code === $valueCode) {
                return $row;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        return [
            'budget' => $this->budget->name,
            'currency' => $this->currency->code,
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'rows' => array_map(fn (BudgetRow $row): array => [
                'code' => $row->account->code,
                'name' => $row->account->displayName(),
                'value' => $row->value?->code,
                'value_name' => $row->value?->displayName(),
                'planned' => $row->planned->amount(),
                'actual' => $row->actual->amount(),
                'remaining' => $row->remaining()->amount(),
                'percent' => $row->percent(),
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
        return Csv::write(['code', 'name', 'value', 'planned', 'actual', 'remaining', 'percent'], array_map(fn (BudgetRow $row): array => [
            $row->account->code,
            $row->account->displayName(),
            $row->value?->code,
            $row->planned,
            $row->actual,
            $row->remaining(),
            $row->percent(),
        ], $this->rows));
    }
}
