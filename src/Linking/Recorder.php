<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\Postable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AlreadyRecorded;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPosting;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Keeps one live entry per document and event.
 */
final readonly class Recorder
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private PostingRules $rules,
        private Sequences $sequences,
    ) {}

    /**
     * Safe to repeat: the same data returns the entry that is already there.
     */
    public function record(Model&Postable $document, string $event): JournalEntry
    {
        return $this->whileLocked($document, function () use ($document, $event): JournalEntry {
            $data = $document->toPosting($event);
            $current = $this->current($document, $event);

            if ($current === null) {
                return $this->post($document, $event, $data);
            }

            if ($current->fingerprint !== $data->fingerprint()) {
                throw new AlreadyRecorded(
                    "[{$event}] of this document is already in entry [{$current->number}], with other amounts. Use rerecord() to replace it.",
                    ['event' => $event, 'entry' => $current->id],
                );
            }

            return $current;
        });
    }

    /**
     * After the document was edited: reverses the entry and posts it again.
     * Does nothing when the amounts did not change.
     */
    public function rerecord(Model&Postable $document, string $event, DateTimeInterface|string|null $reverseOn = null): JournalEntry
    {
        return $this->whileLocked($document, function () use ($document, $event, $reverseOn): JournalEntry {
            $data = $document->toPosting($event);
            $current = $this->current($document, $event);

            if ($current !== null && $current->fingerprint === $data->fingerprint()) {
                return $current;
            }

            if ($current !== null) {
                $this->ledger->reverse($current, $reverseOn);
            }

            return $this->post($document, $event, $data);
        });
    }

    /**
     * After the document was cancelled. Returns the reversal, or null when
     * there was nothing to reverse.
     */
    public function unrecord(Model $document, string $event, DateTimeInterface|string|null $on = null): ?JournalEntry
    {
        return $this->whileLocked($document, function () use ($document, $event, $on): ?JournalEntry {
            $current = $this->current($document, $event);

            return $current === null ? null : $this->ledger->reverse($current, $on);
        });
    }

    /**
     * The entry of the event that is still in force.
     */
    public function current(Model $document, string $event): ?JournalEntry
    {
        $latest = $this->entries($document, $event)->latest('posting_order')->first();

        return $latest === null || $latest->isReversed() ? null : $latest;
    }

    /**
     * @template T of JournalEntry|null
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function whileLocked(Model $document, callable $work): ?JournalEntry
    {
        if ($document->getKey() === null) {
            throw new InvalidPosting('A document must be saved before it is recorded.', ['model' => $document::class]);
        }

        return DB::transaction(function () use ($work): ?JournalEntry {
            $this->sequences->lockLedger($this->entity);

            return $work();
        });
    }

    private function post(Model $document, string $event, PostingData $data): JournalEntry
    {
        [$rule, $journal] = $this->rules->resolve($event);

        $entry = (new JournalBuilder($this->ledger, $journal ?? (string) config('accounting.entries.default_journal')))
            ->on($data->date())
            ->memo($data->getMemo() ?? $data->getReference())
            ->allowControlAccounts()
            ->recorded($document, $event, $data->fingerprint())
            ->idempotencyKey($this->key($document, $event));

        $rule->apply($data, $entry);

        return $entry->post();
    }

    /**
     * Counts how often the event was posted, so a second entry for the same
     * round breaks a unique index, even if this transaction cannot see the first.
     */
    private function key(Model $document, string $event): string
    {
        $subject = json_encode([$document->getMorphClass(), (string) $document->getKey(), $event], JSON_THROW_ON_ERROR);

        return 'record:'.hash('sha256', $subject).':'.$this->entries($document, $event)->count();
    }

    /**
     * @return Builder<JournalEntry>
     */
    private function entries(Model $document, string $event): Builder
    {
        return JournalEntry::query()
            ->where('entity_id', $this->entity->id)
            ->where('source_type', $document->getMorphClass())
            ->where('source_id', (string) $document->getKey())
            ->where('source_event', $event)
            ->where('type', '!=', EntryType::Reversal)
            ->posted();
    }
}
