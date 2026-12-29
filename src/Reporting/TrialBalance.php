<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * Every account's opening balance, movement and closing balance, in the base
 * currency. Group rows repeat their children, so totals skip them.
 */
final readonly class TrialBalance implements Report
{
    private const array COLUMNS = ['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'];

    /**
     * @param  list<TrialBalanceRow>  $rows
     */
    public function __construct(
        public Currency $currency,
        public ?CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $rows,
    ) {}

    public function row(string $accountCode): ?TrialBalanceRow
    {
        foreach ($this->rows as $row) {
            if ($row->account->code === $accountCode) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, Money>
     */
    public function totals(): array
    {
        $totals = array_fill_keys(self::COLUMNS, Money::zero($this->currency));

        foreach ($this->rows as $row) {
            if ($row->account->is_group) {
                continue;
            }

            foreach (array_combine(self::COLUMNS, $row->columns()) as $column => $money) {
                $totals[$column] = $totals[$column]->plus($money);
            }
        }

        return $totals;
    }

    public function isBalanced(): bool
    {
        $totals = $this->totals();

        return $totals['opening_debit']->equals($totals['opening_credit'])
            && $totals['debit']->equals($totals['credit'])
            && $totals['closing_debit']->equals($totals['closing_credit']);
    }

    public function toArray(): array
    {
        return [
            'currency' => $this->currency->code,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'rows' => array_map(fn (TrialBalanceRow $row): array => [
                'code' => $row->account->code,
                'name' => $row->account->displayName(),
                'type' => $row->account->type->value,
                'level' => $row->level,
                'is_group' => $row->account->is_group,
            ] + $this->amounts($row->columns()), $this->rows),
            'totals' => $this->amounts(array_values($this->totals())),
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
            ['code', 'name', ...self::COLUMNS],
            [
                ...array_map(
                    fn (TrialBalanceRow $row): array => [$row->account->code, $row->account->displayName(), ...$row->columns()],
                    $this->rows,
                ),
                ['', '', ...array_values($this->totals())],
            ],
        );
    }

    /**
     * @param  list<Money>  $columns
     * @return array<string, string>
     */
    private function amounts(array $columns): array
    {
        return array_combine(self::COLUMNS, array_map(fn (Money $money): string => $money->amount(), $columns));
    }
}
