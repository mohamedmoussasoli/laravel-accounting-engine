<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntryNotDraft;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidReversal;
use MohamedMoussaSoli\Accounting\Exceptions\OutdatedRecord;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Posting\EntryPreparer;
use MohamedMoussaSoli\Accounting\Ledger\Posting\EntryRequest;
use MohamedMoussaSoli\Accounting\Ledger\Posting\LedgerWriter;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedLine;

/**
 * What can be done with the entries of one entity.
 */
final readonly class Ledger
{
    public function __construct(
        private Entity $entity,
        private EntryPreparer $preparer,
        private LedgerWriter $writer,
        private Periods $periods,
        private Sequences $sequences,
    ) {}

    /**
     * A retry with the same idempotency key gets the first entry back, even
     * when its period has closed or its rate has disappeared since.
     */
    public function post(EntryRequest $request): JournalEntry
    {
        return $this->writer->alreadyPosted($request)
            ?? $this->writer->post($this->preparer->prepare($request));
    }

    /**
     * Posts lines that were worked out from the ledger itself.
     *
     * @internal
     */
    public function postPrepared(PreparedEntry $entry): JournalEntry
    {
        return $this->writer->post($entry);
    }

    /**
     * Takes the ledger lock and makes sure that every posted entry can be seen.
     * Sums of the whole ledger need that: the host may have started its
     * transaction before the last entries were posted.
     *
     * @internal
     */
    public function lockComplete(): void
    {
        $this->sequences->lockLedger($this->entity);
        $seen = (int) JournalEntry::query()->where('entity_id', $this->entity->id)->max('posting_order');

        if ($seen !== $this->sequences->last($this->entity, Sequences::POSTED)) {
            throw new OutdatedRecord('Somebody else posted to the ledger in the meantime. Try again.', ['entity' => $this->entity->code]);
        }
    }

    /**
     * Amounts and rates are fixed now, not when the draft is posted.
     */
    public function saveDraft(EntryRequest $request): JournalEntry
    {
        return $this->writer->saveDraft($this->preparer->prepare($request));
    }

    public function postDraft(JournalEntry $draft, bool $allowSoftClosed = false, bool $allowControlAccounts = false): JournalEntry
    {
        $this->assertOwn($draft);

        return DB::transaction(function () use ($draft, $allowSoftClosed, $allowControlAccounts): JournalEntry {
            $this->sequences->lockLedger($this->entity);

            $draft = JournalEntry::query()->lockForUpdate()->find($draft->id)
                ?? throw new EntryNotDraft('The draft no longer exists.', ['entry' => $draft->id]);

            return $this->writer->post(new PreparedEntry(
                entity: $this->entity,
                journal: $draft->journal,
                date: $draft->entry_date,
                lines: $this->storedLines($draft),
                memo: $draft->memo,
                type: $draft->type,
                adjusting: $draft->is_adjusting,
                allowSoftClosed: $allowSoftClosed,
                allowControlAccounts: $allowControlAccounts,
            ), $draft);
        });
    }

    public function deleteDraft(JournalEntry $draft): void
    {
        $this->assertOwn($draft);
        $this->writer->deleteDraft($draft);
    }

    /**
     * Posts the mirror image, at the original amounts and rates. Without a date
     * it lands on the original day, or today when that period is closed.
     */
    public function reverse(
        JournalEntry $entry,
        DateTimeInterface|string|null $on = null,
        ?string $memo = null,
        bool $allowSoftClosed = false,
    ): JournalEntry {
        $this->assertOwn($entry);

        $problem = match (true) {
            ! $entry->isPosted() => 'it is not posted',
            $entry->type === EntryType::Reversal => 'it is a reversal itself. Post a new entry instead',
            $entry->type === EntryType::Closing => 'it closes a fiscal year. Reopen the year instead',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidReversal("The entry cannot be reversed: {$problem}.", ['entry' => $entry->id]);
        }

        return $this->mirror($entry, $on, $memo, $allowSoftClosed);
    }

    /**
     * Reverses without asking whether that is wise.
     *
     * @internal
     */
    public function mirror(JournalEntry $entry, DateTimeInterface|string|null $on = null, ?string $memo = null, bool $allowSoftClosed = false): JournalEntry
    {
        $adjusting = $entry->is_adjusting;

        if ($on !== null) {
            $date = LedgerDate::parse($on);
            $adjusting = $adjusting && $date->equalTo($entry->entry_date);
        } else {
            $date = $this->periods->openDay($entry->entry_date, $adjusting, $allowSoftClosed);
            $adjusting = $adjusting && $date->equalTo($entry->entry_date);
        }

        if ($date->isBefore($entry->entry_date)) {
            throw new InvalidReversal(
                'An entry cannot be reversed before its own date.',
                ['entry' => $entry->id, 'entry_date' => $entry->entry_date->format('Y-m-d'), 'date' => $date->format('Y-m-d')],
            );
        }

        return $this->writer->post(new PreparedEntry(
            entity: $this->entity,
            journal: $entry->journal,
            date: $date,
            lines: $this->storedLines($entry, mirrored: true),
            memo: $memo ?? "Reversal of {$entry->number}",
            type: EntryType::Reversal,
            adjusting: $adjusting,
            sourceType: $entry->source_type,
            sourceId: $entry->source_id,
            sourceEvent: $entry->source_event,
            allowSoftClosed: $allowSoftClosed,
            reversalOf: $entry,
        ));
    }

    /**
     * Posted lines never change, so they need no lock, unless the transaction's
     * snapshot is older than the entry and cannot see them.
     *
     * @return list<PreparedLine>
     */
    private function storedLines(JournalEntry $entry, bool $mirrored = false): array
    {
        $query = $entry->lines()->with(['account', 'dimensions']);
        $lines = $entry->isPosted() ? (clone $query)->get() : $query->getRelated()->newCollection();

        if ($lines->isEmpty()) {
            $lines = $query->sharedLock()->get();
        }

        return array_values($lines->map(
            fn (JournalLine $line): PreparedLine => PreparedLine::stored($line, $mirrored ? $line->side()->opposite() : null),
        )->all());
    }

    private function assertOwn(JournalEntry $entry): void
    {
        if ($entry->entity_id !== $this->entity->id) {
            throw new EntityMismatch(
                "The entry does not belong to entity [{$this->entity->code}].",
                ['entity' => $this->entity->code, 'entry' => $entry->id],
            );
        }
    }
}
