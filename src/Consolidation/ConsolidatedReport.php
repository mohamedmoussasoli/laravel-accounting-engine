<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Consolidation;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Reporting\BalanceSheet;
use MohamedMoussaSoli\Accounting\Reporting\Csv;
use MohamedMoussaSoli\Accounting\Reporting\IncomeStatement;

/**
 * The statements of a group, and the worksheet that shows which company every
 * amount comes from.
 *
 * Its income statement has the whole profit. Its balance sheet shows the part
 * of other owners with the non-controlling interests, and only what belongs to
 * the group as current earnings.
 */
final readonly class ConsolidatedReport implements Report
{
    /**
     * @param  list<ConsolidatedRow>  $rows
     * @param  Money  $othersProfit  the part of the profit that belongs to other owners
     * @param  array<string, Money>  $unmatched  what one side has more than the other, by "debit role/credit role"
     */
    public function __construct(
        public Currency $currency,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $rows,
        public IncomeStatement $incomeStatement,
        public BalanceSheet $balanceSheet,
        public Money $othersProfit,
        public array $unmatched,
    ) {}

    /**
     * What the owners of the parent earned.
     */
    public function groupProfit(): Money
    {
        return $this->incomeStatement->netProfit->minus($this->othersProfit);
    }

    public function row(string $accountCode): ?ConsolidatedRow
    {
        foreach ($this->rows as $row) {
            if ($row->account->code === $accountCode) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $amounts = fn (array $monies): array => array_map(fn (Money $money): string => $money->amount(), $monies);

        return [
            'currency' => $this->currency->code,
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'rows' => array_map(fn (ConsolidatedRow $row): array => [
                'code' => $row->account->code,
                'name' => $row->account->displayName(),
                'amounts' => $amounts($row->amounts),
                'eliminated' => $row->eliminated->amount(),
                'total' => $row->total->amount(),
            ], $this->rows),
            'income_statement' => $this->incomeStatement->toArray(),
            'balance_sheet' => $this->balanceSheet->toArray(),
            'group_profit' => $this->groupProfit()->amount(),
            'others_profit' => $this->othersProfit->amount(),
            'unmatched' => $amounts($this->unmatched),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * The worksheet. The statements have a file of their own.
     */
    public function toCsv(): string
    {
        $entities = array_map(strval(...), array_keys($this->rows[0]->amounts ?? []));

        return Csv::write(
            ['code', 'name', ...$entities, 'eliminated', 'total'],
            array_map(fn (ConsolidatedRow $row): array => [$row->account->code, $row->account->displayName(), ...array_values($row->amounts), $row->eliminated, $row->total], $this->rows),
        );
    }
}
