<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use Carbon\CarbonImmutable;
use JsonSerializable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

/**
 * The movements of one party with a running balance. A positive balance is
 * what the party owes; a negative one is owed to it.
 */
final readonly class PartyStatement implements JsonSerializable
{
    /**
     * @param  list<StatementLine>  $lines
     */
    public function __construct(
        public Party $party,
        public ?CarbonImmutable $from,
        public CarbonImmutable $to,
        public Money $opening,
        public Money $closing,
        public array $lines,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'party' => ['type' => $this->party->type, 'id' => $this->party->id, 'name' => $this->party->displayName()],
            'currency' => $this->opening->currency->code,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'opening' => $this->opening->amount(),
            'lines' => array_map(fn (StatementLine $row): array => [
                'date' => $row->line->entry->entry_date->format('Y-m-d'),
                'entry' => $row->line->entry->number,
                'reference' => $row->line->reference,
                'description' => $row->line->description ?? $row->line->entry->memo,
                'debit' => $row->debit->amount(),
                'credit' => $row->credit->amount(),
                'balance' => $row->balance->amount(),
            ], $this->lines),
            'closing' => $this->closing->amount(),
        ];
    }

    public function toCsv(): string
    {
        return Csv::write(['date', 'entry', 'reference', 'description', 'debit', 'credit', 'balance'], [
            [$this->from?->format('Y-m-d') ?? '', '', '', 'Opening balance', '', '', $this->opening],
            ...array_map(fn (StatementLine $row): array => [
                $row->line->entry->entry_date->format('Y-m-d'), $row->line->entry->number, $row->line->reference ?? '', $row->line->description ?? $row->line->entry->memo ?? '', $row->debit, $row->credit, $row->balance,
            ], $this->lines),
        ]);
    }
}
