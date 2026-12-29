<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * Money that came in is positive, money that went out is negative. An account
 * can be in a section twice over with its counterpart, such as depreciation and
 * accumulated depreciation, which then are nothing together.
 */
final readonly class CashFlow implements Report
{
    /**
     * @param  Money  $profit  where the operating section starts
     * @param  Money  $exchange  what rates did to money that nobody touched
     */
    public function __construct(
        public Currency $currency,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public Money $profit,
        public StatementSection $operating,
        public StatementSection $investing,
        public StatementSection $financing,
        public Money $exchange,
        public Money $opening,
        public Money $closing,
    ) {}

    /**
     * How much more money there is than at the start.
     */
    public function change(): Money
    {
        return $this->operating->total->plus($this->investing->total)->plus($this->financing->total)->plus($this->exchange);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency->code,
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'profit' => $this->profit->amount(),
            'operating' => $this->operating->toArray(),
            'investing' => $this->investing->toArray(),
            'financing' => $this->financing->toArray(),
            'exchange_differences' => $this->exchange->amount(),
            'change' => $this->change()->amount(),
            'opening' => $this->opening->amount(),
            'closing' => $this->closing->amount(),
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
        $rows = [['Net profit', '', '', $this->profit]];

        foreach ([$this->operating, $this->investing, $this->financing] as $section) {
            foreach ($section->rows as $row) {
                $rows[] = [$section->displayName(), $row->account->code, $row->account->displayName(), $row->amount];
            }

            $rows[] = [$section->displayName(), '', '', $section->total];
        }

        return Csv::write(['section', 'code', 'name', 'amount'], [
            ...$rows,
            ['Exchange differences on cash', '', '', $this->exchange],
            ['Change in cash', '', '', $this->change()],
            ['Opening cash', '', '', $this->opening],
            ['Closing cash', '', '', $this->closing],
        ]);
    }
}
