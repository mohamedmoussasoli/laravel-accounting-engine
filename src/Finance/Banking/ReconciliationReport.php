<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Banking;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatementLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

/**
 * Explains why the bank and the books disagree on the last day of a statement:
 *
 *   books - outstanding + early + unrecorded + difference = bank
 */
final readonly class ReconciliationReport implements Report
{
    /**
     * @param  Money  $bank  the closing balance of the statement
     * @param  Money  $books  the balance of the account in the ledger that day
     * @param  list<JournalLine>  $outstanding  in the books, not yet at the bank
     * @param  list<JournalLine>  $early  at the bank, in the books only later
     * @param  list<BankStatementLine>  $unrecorded  at the bank, not matched with the books
     * @param  Money  $difference  what nothing explains, such as an opening balance that was never matched
     */
    public function __construct(
        public BankStatement $statement,
        public Money $bank,
        public Money $books,
        public array $outstanding,
        public array $early,
        public array $unrecorded,
        public Money $difference,
    ) {}

    public function isReconciled(): bool
    {
        return $this->unrecorded === [] && $this->difference->isZero();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $line = fn (JournalLine $line): array => $this->row($line->entry->entry_date, $line->entry->number, $line->reference, BookLines::signed($line));

        return [
            'account' => $this->statement->moneyAccount->account->code,
            'currency' => $this->bank->currency->code,
            'from' => $this->statement->starts_on->format('Y-m-d'),
            'to' => $this->statement->ends_on->format('Y-m-d'),
            'bank' => $this->bank->amount(),
            'books' => $this->books->amount(),
            'outstanding' => array_map($line, $this->outstanding),
            'early' => array_map($line, $this->early),
            'unrecorded' => array_map(fn (BankStatementLine $line): array => $this->row($line->booked_on, $line->description, $line->reference, $line->money()), $this->unrecorded),
            'difference' => $this->difference->amount(),
            'reconciled' => $this->isReconciled(),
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
        $end = $this->statement->ends_on->format('Y-m-d');
        $rows = [['books', $end, null, null, $this->books]];

        foreach (['outstanding' => $this->outstanding, 'early' => $this->early] as $part => $lines) {
            foreach ($lines as $line) {
                $amount = BookLines::signed($line);
                $rows[] = [$part, $line->entry->entry_date->format('Y-m-d'), $line->entry->number, $line->reference, $part === 'early' ? $amount : $amount->negated()];
            }
        }

        foreach ($this->unrecorded as $line) {
            $rows[] = ['unrecorded', $line->booked_on->format('Y-m-d'), $line->description, $line->reference, $line->money()];
        }

        return Csv::write(['part', 'date', 'description', 'reference', 'amount'], [...$rows, ['difference', $end, null, null, $this->difference], ['bank', $end, null, null, $this->bank]]);
    }

    /**
     * @return array{date: string, description: string|null, reference: string|null, amount: string}
     */
    private function row(CarbonImmutable $date, ?string $description, ?string $reference, Money $amount): array
    {
        return ['date' => $date->format('Y-m-d'), 'description' => $description, 'reference' => $reference, 'amount' => $amount->amount()];
    }
}
