<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * Every amount is what it adds to the profit: revenue is positive and costs are
 * negative, so a subtotal is a plain sum.
 */
final readonly class IncomeStatement implements Report
{
    /**
     * @param  list<StatementSection>  $sections
     * @param  array{string, string}|null  $dimension  the dimension and value it is limited to
     */
    public function __construct(
        public Currency $currency,
        public ?CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $sections,
        public Money $netProfit,
        public ?array $dimension = null,
    ) {}

    public function section(string $key): ?StatementSection
    {
        foreach ($this->sections as $section) {
            if ($section->key === $key) {
                return $section;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        return [
            'currency' => $this->currency->code,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'dimension' => $this->dimension,
            'sections' => array_map(fn (StatementSection $section): array => $section->toArray(), $this->sections),
            'net_profit' => $this->netProfit->amount(),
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

        foreach ($this->sections as $section) {
            foreach ($section->rows as $row) {
                $rows[] = [$section->displayName(), $row->account->code, $row->account->displayName(), $row->amount];
            }

            $rows[] = [$section->displayName(), '', '', $section->total];
        }

        return Csv::write(['section', 'code', 'name', 'amount'], [...$rows, ['Net profit', '', '', $this->netProfit]]);
    }
}
