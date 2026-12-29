<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\CurrencyRepository;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotPostable;
use MohamedMoussaSoli\Accounting\Exceptions\AlreadyReversed;
use MohamedMoussaSoli\Accounting\Exceptions\ControlAccountProtected;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntryNotDraft;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\PartyRequired;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Ledger\Balances\BalanceUpdater;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Events\JournalEntryPosted;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\Journal;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;
use MohamedMoussaSoli\Accounting\Ledger\Periods;

/**
 * The only code that writes to the ledger.
 */
final readonly class LedgerWriter
{
    public function __construct(
        private Entity $entity,
        private Periods $periods,
        private EntryBalancer $balancer,
        private BalanceUpdater $balances,
        private Sequences $sequences,
        private CurrencyRepository $currencies,
        private AuditLog $audit,
        private ActorResolver $actors,
        private Dimensions $dimensions,
        private FeatureManager $features,
        private PostingHooks $hooks,
    ) {}

    /**
     * Posts in one transaction that joins the caller's, if there is one.
     *
     * @param  JournalEntry|null  $draft  the stored draft that $prepared was read from
     */
    public function post(PreparedEntry $prepared, ?JournalEntry $draft = null): JournalEntry
    {
        try {
            return $this->write($prepared, $draft);
        } catch (UniqueConstraintViolationException $exception) {
            // Another process was first, but this transaction has an older
            // snapshot and could not see its entry.
            $this->assertNotReversed($prepared, lock: true);

            return $this->alreadyPosted($prepared, lock: true) ?? throw $exception;
        }
    }

    private function write(PreparedEntry $prepared, ?JournalEntry $draft): JournalEntry
    {
        return DB::transaction(function () use ($prepared, $draft): JournalEntry {
            $this->sequences->lockLedger($this->entity);

            if ($draft === null && ($existing = $this->alreadyPosted($prepared)) !== null) {
                return $existing;
            }

            if ($draft !== null) {
                $this->assertStillDraft($draft);
                $this->deleteLines($draft);
            }

            $this->assertNotReversed($prepared);

            $period = $this->openPeriod($prepared);
            $lines = $this->balancer->balance($prepared);
            $this->assertAccounts($prepared, $lines);

            // Saved as a draft first, so that database triggers can refuse any
            // line that is added to a posted entry.
            $entry = $draft ?? $this->create($prepared);
            $this->insertLines($entry, $lines);
            $this->balances->add($period, $lines);

            [$number, $key, $value] = $this->number($prepared->journal, $period);

            $entry->update([
                'period_id' => $period->id,
                'number' => $number,
                'posting_order' => $this->sequences->next($this->entity, Sequences::POSTED),
                'sequence_key' => $key,
                'sequence_value' => $value,
                'total' => $this->total($lines)->minor,
                'status' => EntryStatus::Posted,
                'posted_by' => $this->actors->actorId(),
                'posted_at' => now(),
            ]);

            $this->audit->record($this->entity->id, 'entry.posted', $entry, ['number' => $number, 'total' => (string) $entry->totalMoney()]);

            $this->hooks->posted($this->entity, $entry);

            event(new JournalEntryPosted($entry));

            return $entry;
        });
    }

    /**
     * A draft may be unbalanced, but its lines must be usable.
     */
    public function saveDraft(PreparedEntry $prepared): JournalEntry
    {
        try {
            return $this->writeDraft($prepared);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->existing($prepared, lock: true) ?? throw $exception;
        }
    }

    private function writeDraft(PreparedEntry $prepared): JournalEntry
    {
        return DB::transaction(function () use ($prepared): JournalEntry {
            $this->sequences->lockLedger($this->entity);

            if (($existing = $this->existing($prepared)) !== null) {
                return $existing;
            }

            $period = $this->periods->on($prepared->date, $prepared->adjusting, lock: true);

            if ($period->status === PeriodStatus::Closed) {
                throw $this->periodClosed($period);
            }

            $this->assertAccounts($prepared, $prepared->lines);

            $entry = $this->create($prepared);
            $this->insertLines($entry, $prepared->lines);
            $entry->update(['total' => $this->total($prepared->lines)->minor]);

            return $entry;
        });
    }

    public function deleteDraft(JournalEntry $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $this->sequences->lockLedger($this->entity);
            $this->assertStillDraft($draft);

            $this->deleteLines($draft);
            $draft->delete();

            $this->audit->record($this->entity->id, 'entry.draft_deleted', $draft, ['total' => (string) $draft->totalMoney()]);
        });
    }

    /**
     * The entry an earlier call with the same idempotency key posted.
     */
    public function alreadyPosted(PreparedEntry|EntryRequest $wanted, bool $lock = false): ?JournalEntry
    {
        $entry = $this->existing($wanted, $lock);

        if ($entry !== null && ! $entry->isPosted()) {
            throw new IdempotencyConflict(
                "The idempotency key [{$wanted->idempotencyKey}] belongs to a draft. Post that draft instead.",
                ['key' => $wanted->idempotencyKey, 'entry' => $entry->id],
            );
        }

        return $entry;
    }

    private function existing(PreparedEntry|EntryRequest $wanted, bool $lock = false): ?JournalEntry
    {
        if ($wanted->idempotencyKey === null) {
            return null;
        }

        $entry = JournalEntry::query()
            ->where('entity_id', $this->entity->id)
            ->where('idempotency_key', $wanted->idempotencyKey)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        $fingerprint = $wanted instanceof EntryRequest ? $wanted->fingerprint() : $wanted->fingerprint;

        if ($entry !== null && $entry->fingerprint !== $fingerprint) {
            throw new IdempotencyConflict(
                "The idempotency key [{$wanted->idempotencyKey}] was already used for a different entry.",
                ['key' => $wanted->idempotencyKey, 'entry' => $entry->id],
            );
        }

        return $entry;
    }

    private function assertNotReversed(PreparedEntry $prepared, bool $lock = false): void
    {
        $original = $prepared->reversalOf;

        if ($original !== null && $this->reversalOf($original, $lock) !== null) {
            throw new AlreadyReversed("Entry [{$original->number}] is already reversed.", ['entry' => $original->id]);
        }
    }

    private function reversalOf(JournalEntry $original, bool $lock): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('reversal_of_id', $original->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    private function assertStillDraft(JournalEntry $draft): void
    {
        $status = JournalEntry::query()->whereKey($draft->id)->lockForUpdate()->first()?->status;

        if ($status !== EntryStatus::Draft) {
            throw new EntryNotDraft('The entry is not a draft any more.', ['entry' => $draft->id, 'status' => $status?->value]);
        }
    }

    private function openPeriod(PreparedEntry $prepared): Period
    {
        $period = $this->periods->on($prepared->date, $prepared->adjusting, lock: true);

        if (! $period->status->accepts($prepared->allowSoftClosed)) {
            throw $this->periodClosed($period);
        }

        return $period;
    }

    private function periodClosed(Period $period): PeriodClosed
    {
        return new PeriodClosed(
            "Period [{$period->label()}] is {$period->status->value} and does not accept this entry.",
            ['period' => $period->label(), 'status' => $period->status->value],
        );
    }

    /**
     * Reads the accounts again under the lock. A reversal skips the rules that
     * may have changed since the original was posted, or it could get stuck.
     *
     * @param  list<PreparedLine>  $lines
     */
    private function assertAccounts(PreparedEntry $prepared, array $lines): void
    {
        $ids = array_unique(array_map(fn (PreparedLine $line): int => $line->account->id, $lines));
        sort($ids);

        if ($prepared->reversalOf === null && $this->features->enabled('dimensions')) {
            $this->dimensions->assertUsable($this->analysed($prepared, $lines));
        }

        $accounts = Account::query()->whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');

        foreach ($lines as $line) {
            $this->currencies->lock($line->money->currency);
            $this->currencies->lock($line->base->currency);

            $account = $accounts->get($line->account->id);
            $context = ['account' => $line->account->code];

            if ($account === null) {
                throw new AccountNotPostable("Account [{$line->account->code}] no longer exists.", $context);
            }

            if ($prepared->reversalOf !== null) {
                continue;
            }

            if ($account->is_group || (! $account->is_active && ! $prepared->type->followsBalances())) {
                $reason = $account->is_group ? 'is a group account' : 'is inactive';

                throw new AccountNotPostable("Account [{$account->code}] {$reason} and cannot be posted to.", $context);
            }

            if ($account->currency !== null && $account->currency !== $line->money->currency->code) {
                throw new CurrencyMismatch(
                    "Account [{$account->code}] only accepts {$account->currency}, not {$line->money->currency->code}.",
                    $context + ['expected' => $account->currency, 'actual' => $line->money->currency->code],
                );
            }

            if ($account->is_control && ! $prepared->allowControlAccounts) {
                throw new ControlAccountProtected("Account [{$account->code}] is a control account, closed to manual entries.", $context);
            }

            if ($account->is_control && $line->partyId === null) {
                throw new PartyRequired("Account [{$account->code}] is a control account and needs a party on every line.", $context);
            }
        }
    }

    /**
     * Closing a year is no activity of a cost center, and neither is the new
     * value of a foreign balance. The gain or loss it brings is.
     *
     * @param  list<PreparedLine>  $lines
     * @return list<PreparedLine>
     */
    private function analysed(PreparedEntry $prepared, array $lines): array
    {
        return match ($prepared->type) {
            EntryType::Closing => [],
            EntryType::Revaluation => array_values(array_filter($lines, fn (PreparedLine $line): bool => ! $line->money->isZero())),
            default => $lines,
        };
    }

    private function create(PreparedEntry $prepared): JournalEntry
    {
        return JournalEntry::query()->create([
            'entity_id' => $this->entity->id,
            'journal_id' => $prepared->journal->id,
            'period_id' => null,
            'number' => null,
            'posting_order' => null,
            'entry_date' => $prepared->date,
            'is_adjusting' => $prepared->adjusting,
            'type' => $prepared->type,
            'status' => EntryStatus::Draft,
            'memo' => $prepared->memo,
            'base_currency' => $this->entity->base_currency,
            'total' => 0,
            'reversal_of_id' => $prepared->reversalOf?->id,
            'source_type' => $prepared->sourceType,
            'source_id' => $prepared->sourceId,
            'source_event' => $prepared->sourceEvent,
            'idempotency_key' => $prepared->idempotencyKey,
            'fingerprint' => $prepared->fingerprint,
            'created_by' => $this->actors->actorId(),
            'submitted_by' => null,
            'approved_by' => null,
        ]);
    }

    /**
     * @param  list<PreparedLine>  $lines
     */
    private function insertLines(JournalEntry $entry, array $lines): void
    {
        $rows = array_map(
            fn (PreparedLine $line, int $index): array => $line->toRow($entry->id, $index + 1),
            $lines,
            array_keys($lines),
        );

        foreach (array_chunk($rows, 50) as $chunk) {
            JournalLine::query()->insert($chunk);
        }

        $this->insertShares($entry, $lines);
        $entry->unsetRelation('lines');
    }

    /**
     * @param  list<PreparedLine>  $lines
     */
    private function insertShares(JournalEntry $entry, array $lines): void
    {
        if (array_filter($lines, fn (PreparedLine $line): bool => $line->shares !== []) === []) {
            return;
        }

        $ids = JournalLine::query()->where('entry_id', $entry->id)->pluck('id', 'line_no');
        $rows = [];

        foreach ($lines as $index => $line) {
            foreach ($line->shares as $share) {
                $rows[] = $share->toRow($ids[$index + 1]);
            }
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            LineDimension::query()->insert($chunk);
        }
    }

    private function deleteLines(JournalEntry $draft): void
    {
        $lines = JournalLine::query()->where('entry_id', $draft->id);

        LineDimension::query()->whereIn('line_id', (clone $lines)->select('id'))->delete();
        $lines->delete();
    }

    /**
     * The sequence restarts for whatever the number itself spells out, so two
     * entries can never get the same number.
     *
     * @return array{string, string, int}
     */
    private function number(Journal $journal, Period $period): array
    {
        $format = (string) config('accounting.entries.number_format');
        $key = 'entry'
            .(str_contains($format, '{journal}') ? ":journal:{$journal->id}" : '')
            .(str_contains($format, '{year}') ? ":year:{$period->fiscal_year_id}" : '');

        $value = $this->sequences->next($this->entity, $key);

        $number = strtr($format, [
            '{journal}' => $journal->code,
            '{year}' => $period->fiscalYear->name,
            '{number}' => str_pad((string) $value, (int) config('accounting.entries.number_padding'), '0', STR_PAD_LEFT),
        ]);

        return [$number, $key, $value];
    }

    /**
     * @param  list<PreparedLine>  $lines
     */
    private function total(array $lines): Money
    {
        $debits = array_filter($lines, fn (PreparedLine $line): bool => $line->side === Side::Debit);

        return array_reduce(
            $debits,
            fn (Money $total, PreparedLine $line): Money => $total->plus($line->base),
            Money::zero($this->entity->baseCurrency()),
        );
    }
}
