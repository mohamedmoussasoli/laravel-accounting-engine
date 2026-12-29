<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use MohamedMoussaSoli\Accounting\Accounting;
use MohamedMoussaSoli\Accounting\Contracts\PostingHook;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;

/**
 * Opens an item for every control account line, whoever posted it. That way the
 * items cannot drift from the ledger.
 */
final readonly class RegisterOpenItems implements PostingHook
{
    public function __construct(private Accounting $accounting) {}

    public function posted(Entity $entity, JournalEntry $entry): void
    {
        $lines = JournalLine::query()
            ->where('entry_id', $entry->id)
            ->whereIn('account_id', Account::query()->where('entity_id', $entity->id)->where('is_control', true)->select('id'))
            ->orderBy('line_no')
            ->get();

        $rows = [];

        foreach ($lines as $line) {
            // A line without an amount only corrects the base value of a settlement.
            if ($line->debit + $line->credit === 0) {
                continue;
            }

            $rows[] = [
                'entity_id' => $entity->id,
                'line_id' => $line->id,
                'account_id' => $line->account_id,
                'party_type' => $line->party_type,
                'party_id' => $line->party_id,
                'side' => $line->side()->value,
                'currency' => $line->currency,
                'amount' => $line->debit + $line->credit,
                'base_amount' => $line->base_debit + $line->base_credit,
                'open_amount' => $line->debit + $line->credit,
                'open_base' => $line->base_debit + $line->base_credit,
                'posted_on' => $entry->entry_date->format('Y-m-d'),
                'due_on' => ($line->due_on ?? $entry->entry_date)->format('Y-m-d'),
                'reference' => $line->reference,
            ];
        }

        foreach (array_chunk($rows, 50) as $chunk) {
            OpenItem::query()->insert($chunk);
        }

        if ($entry->reversal_of_id !== null) {
            $this->accounting->for($entity)->openItems()->cancel($entry);
        }
    }
}
