<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * What the entity owns and owes at the end of a day. Profit that no closing
 * entry has moved to equity yet is shown apart: this year's, and that of the
 * years before.
 */
final readonly class BalanceSheet implements Report
{
    public function __construct(
        public Currency $currency,
        public CarbonImmutable $asOf,
        public StatementSection $assets,
        public StatementSection $liabilities,
        public StatementSection $equity,
        public Money $priorEarnings,
        public Money $currentEarnings,
    ) {}

    public function totalEquity(): Money
    {
        return $this->equity->total->plus($this->priorEarnings)->plus($this->currentEarnings);
    }

    public function isBalanced(): bool
    {
        return $this->assets->total->equals($this->liabilities->total->plus($this->totalEquity()));
    }

    public function toArray(): array
    {
        return [
            'currency' => $this->currency->code,
            'as_of' => $this->asOf->format('Y-m-d'),
            'assets' => $this->assets->toArray(),
            'liabilities' => $this->liabilities->toArray(),
            'equity' => $this->equity->toArray(),
            'prior_earnings' => $this->priorEarnings->amount(),
            'current_earnings' => $this->currentEarnings->amount(),
            'total_equity' => $this->totalEquity()->amount(),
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
        $rows = [];

        foreach ([$this->assets, $this->liabilities, $this->equity] as $section) {
            foreach ($section->rows as $row) {
                $rows[] = [$section->displayName(), $row->account->code, $row->account->displayName(), $row->amount];
            }

            $rows[] = [$section->displayName(), '', '', $section->total];
        }

        return Csv::write(['section', 'code', 'name', 'amount'], [
            ...$rows,
            ['Prior earnings', '', '', $this->priorEarnings],
            ['Current earnings', '', '', $this->currentEarnings],
            ['Total equity', '', '', $this->totalEquity()],
        ]);
    }
}
