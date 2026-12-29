<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Support\LazyCollection;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * The movements of one account with a running balance. Balances are positive on
 * the account's normal side.
 */
final readonly class GeneralLedger implements Report
{
    /**
     * @param  LazyCollection<int, GeneralLedgerLine>  $lines  read from the database as it is walked
     */
    public function __construct(
        public Account $account,
        public ?CarbonImmutable $from,
        public CarbonImmutable $to,
        public Money $opening,
        public Money $closing,
        public LazyCollection $lines,
    ) {}

    public function toArray(): array
    {
        return [
            'account' => ['code' => $this->account->code, 'name' => $this->account->displayName()],
            'currency' => $this->opening->currency->code,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'opening' => $this->opening->amount(),
            'closing' => $this->closing->amount(),
            'lines' => $this->lines->map(fn (GeneralLedgerLine $row): array => [
                'date' => $row->line->entry->entry_date->format('Y-m-d'),
                'entry_id' => $row->line->entry_id,
                'number' => $row->line->entry->number,
                'account' => $row->line->account->code,
                'memo' => $row->line->description ?? $row->line->entry->memo,
                'debit' => $row->debit->amount(),
                'credit' => $row->credit->amount(),
                'balance' => $row->balance->amount(),
            ])->values()->all(),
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
        $rows = function (): iterable {
            yield ['', '', '', 'Opening', '', '', $this->opening];

            foreach ($this->lines as $row) {
                yield [
                    $row->line->entry->entry_date->format('Y-m-d'),
                    $row->line->entry->number,
                    $row->line->account->code,
                    $row->line->description ?? $row->line->entry->memo,
                    $row->debit,
                    $row->credit,
                    $row->balance,
                ];
            }

            yield ['', '', '', 'Closing', '', '', $this->closing];
        };

        return Csv::write(['date', 'number', 'account', 'memo', 'debit', 'credit', 'balance'], $rows());
    }
}
