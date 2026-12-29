<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Approvals;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Approvals\Events\EntryRejected;
use MohamedMoussaSoli\Accounting\Approvals\Events\EntrySubmitted;
use MohamedMoussaSoli\Accounting\Approvals\Models\ApprovalRule;
use MohamedMoussaSoli\Accounting\Approvals\Models\Approver;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Contracts\Planned;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\ApprovalDenied;
use MohamedMoussaSoli\Accounting\Exceptions\ApprovalRequired;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntryNotDraft;
use MohamedMoussaSoli\Accounting\Exceptions\EntryNotPending;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidApproval;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Journals;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * One person writes an entry and another one posts it.
 *
 * This is about entries that people make up themselves. What a document of the
 * host application or a payment posts was decided there.
 */
final readonly class Approvals
{
    public function __construct(
        private Entity $entity,
        private Ledger $ledger,
        private Journals $journals,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
        private ActorResolver $actors,
    ) {}

    /**
     * Until there is a rule, every manual entry needs approval.
     *
     * @param  Money  $amount  up to this total an entry can be posted directly
     * @param  string|null  $journal  code of one journal, which then follows this rule only
     */
    public function requireAbove(Money $amount, ?string $journal = null): ApprovalRule
    {
        $this->assertBase($amount);

        return DB::transaction(function () use ($amount, $journal): ApprovalRule {
            $this->sequences->lockLedger($this->entity);

            $rule = ApprovalRule::query()->updateOrCreate(
                ['entity_id' => $this->entity->id, 'journal_id' => $journal === null ? null : $this->journals->get($journal)->id],
                ['above' => $amount->minor],
            );
            $this->audit->record($this->entity->id, 'approval_rule.set', $rule, ['journal' => $journal, 'above' => (string) $amount]);

            return $rule;
        });
    }

    /**
     * @param  string  $actorId  as given by the ActorResolver
     * @param  Money|null  $upTo  the largest total they may approve, or null for any
     */
    public function allow(string $actorId, ?Money $upTo = null): Approver
    {
        if ($upTo !== null) {
            $this->assertBase($upTo);
        }

        return DB::transaction(function () use ($actorId, $upTo): Approver {
            $this->sequences->lockLedger($this->entity);

            $approver = Approver::query()->updateOrCreate(['entity_id' => $this->entity->id, 'actor_id' => $actorId], ['up_to' => $upTo?->minor]);
            $this->audit->record($this->entity->id, 'approver.allowed', $approver, ['actor' => $actorId, 'up_to' => $upTo === null ? null : (string) $upTo]);

            return $approver;
        });
    }

    public function disallow(string $actorId): void
    {
        DB::transaction(function () use ($actorId): void {
            $this->sequences->lockLedger($this->entity);
            $approver = $this->approver($actorId);

            if ($approver !== null) {
                $approver->delete();
                $this->audit->record($this->entity->id, 'approver.disallowed', $approver, ['actor' => $actorId]);
            }
        });
    }

    /**
     * Posts the entry, or submits it when it needs approval first. A retry with
     * the same idempotency key returns the first entry, posted or not.
     */
    public function post(JournalBuilder $entry): JournalEntry
    {
        try {
            return $entry->post();
        } catch (IdempotencyConflict) {
            return $entry->saveDraft();
        } catch (ApprovalRequired) {
            return DB::transaction(function () use ($entry): JournalEntry {
                $draft = $entry->saveDraft();

                // Somebody else may have used the same key in the meantime.
                return $draft->status === EntryStatus::Draft ? $this->submit($draft) : $draft;
            });
        }
    }

    /**
     * Hands a draft over. From now on it can only be approved or rejected.
     */
    public function submit(JournalEntry $draft): JournalEntry
    {
        $this->features->ensure('approvals');

        return DB::transaction(function () use ($draft): JournalEntry {
            $entry = $this->locked($draft);

            if ($entry->status !== EntryStatus::Draft) {
                throw new EntryNotDraft('The entry is not a draft any more.', ['entry' => $entry->id, 'status' => $entry->status->value]);
            }

            $entry->update(['status' => EntryStatus::Pending, 'submitted_by' => $this->actors->actorId(), 'submitted_at' => now()]);
            $this->audit->record($this->entity->id, 'entry.submitted', $entry, ['total' => (string) $entry->totalMoney()]);
            event(new EntrySubmitted($entry));

            return $entry;
        });
    }

    /**
     * Posts it in the name of whoever acts now, who must be somebody else than
     * the person behind it.
     */
    public function approve(JournalEntry $entry, bool $allowSoftClosed = false, bool $allowControlAccounts = false): JournalEntry
    {
        return DB::transaction(function () use ($entry, $allowSoftClosed, $allowControlAccounts): JournalEntry {
            $entry = $this->waiting($entry);
            $actor = $this->assertMayApprove($entry);

            $entry->update(['status' => EntryStatus::Draft, 'approved_by' => $actor]);
            $this->audit->record($this->entity->id, 'entry.approved', $entry, ['total' => (string) $entry->totalMoney()]);

            return $this->ledger->postDraft($entry, $allowSoftClosed, $allowControlAccounts);
        });
    }

    /**
     * Makes it a draft again. Whoever submitted it can take it back this way.
     */
    public function reject(JournalEntry $entry, string $reason): JournalEntry
    {
        if (trim($reason) === '') {
            throw new InvalidApproval('Give a reason for rejecting an entry.');
        }

        return DB::transaction(function () use ($entry, $reason): JournalEntry {
            $entry = $this->waiting($entry);
            $submittedBy = $entry->submitted_by;

            $entry->update(['status' => EntryStatus::Draft, 'submitted_by' => null, 'submitted_at' => null]);
            $this->audit->record($this->entity->id, 'entry.rejected', $entry, ['reason' => $reason, 'submitted_by' => $submittedBy]);
            event(new EntryRejected($entry, $reason, $submittedBy));

            return $entry;
        });
    }

    /**
     * @return Builder<JournalEntry>
     */
    public function pending(): Builder
    {
        return JournalEntry::query()->where('entity_id', $this->entity->id)->where('status', EntryStatus::Pending);
    }

    /**
     * Whether the rules ask for approval of this entry.
     */
    public function isNeededFor(JournalEntry $entry): bool
    {
        $entry->loadMissing('source');

        if (! in_array($entry->type, [EntryType::Standard, EntryType::Opening], true) || ($entry->source_type !== null && ! $entry->source instanceof Planned)) {
            return false;
        }

        $rules = ApprovalRule::query()
            ->where('entity_id', $this->entity->id)
            ->where(fn (Builder $query) => $query->whereNull('journal_id')->orWhere('journal_id', $entry->journal_id))
            ->get();

        return $entry->total > (($rules->firstWhere('journal_id', $entry->journal_id) ?? $rules->first())->above ?? 0);
    }

    /**
     * Refuses an entry that was not approved. Taking an approved entry back is
     * as much a decision as posting it, so that takes an approver too.
     *
     * @internal
     */
    public function check(JournalEntry $entry): void
    {
        if (! $this->features->enabled('approvals')) {
            return;
        }

        $original = $entry->reversalOf;

        if ($original !== null) {
            if ($this->isNeededFor($original)) {
                $this->assertMayApprove($original);
            }
        } elseif ($entry->approved_by === null && $this->isNeededFor($entry)) {
            throw new ApprovalRequired("An entry of {$entry->totalMoney()} needs approval. Save it as a draft and submit it.", ['total' => (string) $entry->totalMoney()]);
        }
    }

    private function assertMayApprove(JournalEntry $entry): string
    {
        $actor = $this->actors->actorId();
        $approver = $actor === null ? null : $this->approver($actor);
        $total = $entry->totalMoney();
        $planner = $entry->source instanceof Planned ? $entry->source->plannedBy() : null;

        $problem = match (true) {
            $actor === null => 'nobody is signed in',
            in_array($actor, [$entry->created_by, $entry->submitted_by, $planner], true) => 'nobody can approve an entry of their own',
            $approver === null => "[{$actor}] is not an approver",
            $approver->up_to !== null && $approver->up_to < $total->minor => "[{$actor}] can only approve up to ".Money::ofMinor($approver->up_to, $total->currency),
            default => null,
        };

        if ($problem !== null) {
            throw new ApprovalDenied("This entry of {$total} cannot be decided on: {$problem}.", ['entry' => $entry->id, 'actor' => $actor]);
        }

        return (string) $actor;
    }

    private function approver(string $actorId): ?Approver
    {
        return Approver::query()->where('entity_id', $this->entity->id)->where('actor_id', $actorId)->first();
    }

    private function waiting(JournalEntry $entry): JournalEntry
    {
        $entry = $this->locked($entry);

        return $entry->status === EntryStatus::Pending
            ? $entry
            : throw new EntryNotPending('The entry is not waiting for approval.', ['entry' => $entry->id, 'status' => $entry->status->value]);
    }

    /**
     * Read again under the ledger lock.
     */
    private function locked(JournalEntry $entry): JournalEntry
    {
        if ($entry->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The entry does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'entry' => $entry->id]);
        }

        $this->sequences->lockLedger($this->entity);

        return JournalEntry::query()->lockForUpdate()->find($entry->id) ?? throw new EntryNotDraft('The draft no longer exists.', ['entry' => $entry->id]);
    }

    private function assertBase(Money $amount): void
    {
        if ($amount->isNegative() || ! $amount->currency->is($this->entity->baseCurrency())) {
            throw new InvalidApproval("A limit must be in {$this->entity->base_currency} and not negative, [{$amount}] given.", ['amount' => (string) $amount]);
        }
    }
}
