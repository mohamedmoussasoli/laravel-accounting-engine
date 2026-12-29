<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Approvals\Approvals;
use MohamedMoussaSoli\Accounting\Closing\Models\RecurringEntry;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidRecurringEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;

/**
 * Entries that come back every month or so. Run them from the scheduler, once a
 * day or less often: whatever was missed is caught up, each on its own day.
 */
final readonly class RecurringEntries
{
    public function __construct(
        private Entity $entity,
        private RecurringTemplate $template,
        private Sequences $sequences,
        private FeatureManager $features,
        private AuditLog $audit,
        private Approvals $approvals,
        private ActorResolver $actors,
    ) {}

    /**
     * @param  string  $name  its own within the entity
     * @param  JournalBuilder  $entry  what to post. Its date is the first day
     * @param  int  $every  3 with a monthly frequency is once in a quarter
     * @param  DateTimeInterface|string|null  $until  the last day it may fall on
     * @param  int|null  $times  how often in all, instead of $until
     * @param  bool  $asDraft  leaves the entries for a person to post
     */
    public function create(
        string $name,
        JournalBuilder $entry,
        Frequency $frequency = Frequency::Monthly,
        int $every = 1,
        DateTimeInterface|string|null $until = null,
        ?int $times = null,
        bool $asDraft = false,
    ): RecurringEntry {
        $this->features->ensure('recurring');
        $request = $entry->toRequest();
        $until = $until === null ? null : LedgerDate::parse($until);

        $problem = match (true) {
            trim($name) === '' || mb_strlen($name) > 191 => 'its name must have 1 to 191 characters',
            $every < 1 || $every > 1000 => 'it must come back after 1 to 1000 steps',
            $until !== null && $times !== null => 'give either its last day or how often it comes, not both',
            $times !== null && ($times < 1 || $times > 10000) => 'it must come 1 to 10000 times',
            $until !== null && $until->isBefore($request->date) => 'it ends before it starts',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidRecurringEntry("The recurring entry [{$name}] cannot be saved: {$problem}.", ['name' => $name]);
        }

        $values = $this->template->store($request) + [
            'entity_id' => $this->entity->id,
            'name' => $name,
            'planned_by' => $this->actors->actorId(),
            'frequency' => $frequency,
            'every' => $every,
            'as_draft' => $asDraft,
            'starts_on' => $request->date,
            'ends_on' => $times === null ? $until : $frequency->after($request->date, ($times - 1) * $every),
            'passed' => 0,
            'next_on' => $request->date,
            'is_paused' => false,
        ];

        try {
            return DB::transaction(function () use ($values): RecurringEntry {
                $recurring = RecurringEntry::query()->create($values);
                $this->audit->record($this->entity->id, 'recurring_entry.created', $recurring, ['name' => $recurring->name]);

                return $recurring;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvalidRecurringEntry("There already is a recurring entry [{$name}].", ['name' => $name]);
        }
    }

    /**
     * Posts something else from the next day on, such as a higher rent. The
     * days themselves stay, whatever the date of $entry.
     */
    public function change(RecurringEntry $recurring, JournalBuilder $entry): RecurringEntry
    {
        $this->features->ensure('recurring');
        $values = $this->template->store($entry->toRequest()) + ['planned_by' => $this->actors->actorId()];

        return $this->update($recurring, 'changed', fn (RecurringEntry $recurring) => $recurring->fill($values));
    }

    public function pause(RecurringEntry $recurring): RecurringEntry
    {
        return $this->update($recurring, 'paused', fn (RecurringEntry $recurring) => $recurring->fill(['is_paused' => true]));
    }

    /**
     * @param  DateTimeInterface|string  $from  days before this one are skipped
     */
    public function resume(RecurringEntry $recurring, DateTimeInterface|string $from): RecurringEntry
    {
        $from = LedgerDate::parse($from);

        return $this->update($recurring, 'resumed', function (RecurringEntry $recurring) use ($from): void {
            $recurring->fill(['is_paused' => false]);

            while ($recurring->next_on !== null && $recurring->next_on->isBefore($from)) {
                $this->advance($recurring);
            }
        });
    }

    /**
     * Leaves out the next day, for example because its period has closed.
     */
    public function skip(RecurringEntry $recurring): RecurringEntry
    {
        return $this->update($recurring, 'skipped', function (RecurringEntry $recurring): void {
            if ($recurring->next_on === null) {
                throw new InvalidRecurringEntry("The recurring entry [{$recurring->name}] is finished.", ['name' => $recurring->name]);
            }

            $this->advance($recurring);
        });
    }

    /**
     * Posts everything that is due, or submits it when it needs approval. One that fails waits for the next run and
     * does not hold up the others.
     *
     * @param  DateTimeInterface|string|null  $until  the last day to post, or null for today
     */
    public function run(DateTimeInterface|string|null $until = null): ScheduledRun
    {
        $this->features->ensure('recurring');
        $until = $until === null ? LedgerDate::today() : LedgerDate::parse($until);
        [$entries, $failures] = [[], []];

        foreach ($this->query()->due($until)->orderBy('next_on')->orderBy('id')->get() as $recurring) {
            try {
                while (($entry = $this->postNext($recurring, $until)) !== null) {
                    $entries[] = $entry;
                }
            } catch (AccountingException $exception) {
                $recurring->refresh();
                $failures[] = new ScheduledFailure($recurring, $recurring->next_on ?? $until, $exception);
            }
        }

        return new ScheduledRun($entries, $failures);
    }

    /**
     * @return Builder<RecurringEntry>
     */
    public function query(): Builder
    {
        return RecurringEntry::query()->where('entity_id', $this->entity->id);
    }

    /**
     * Another process may be doing the same, so what is next is only known
     * under the lock.
     */
    private function postNext(RecurringEntry $recurring, CarbonImmutable $until): ?JournalEntry
    {
        return DB::transaction(function () use ($recurring, $until): ?JournalEntry {
            $recurring = $this->current($recurring);
            $day = $recurring->next_on;

            if ($day === null || $recurring->is_paused || $day->isAfter($until)) {
                return null;
            }

            $entry = $this->template->entry($recurring, $day);
            $entry = $recurring->as_draft ? $entry->saveDraft() : $this->approvals->post($entry);
            $this->advance($recurring);
            $recurring->save();

            return $entry;
        });
    }

    private function advance(RecurringEntry $recurring): void
    {
        $passed = $recurring->passed + 1;
        $next = $recurring->frequency->after($recurring->starts_on, $passed * $recurring->every);

        $recurring->fill([
            'passed' => $passed,
            'next_on' => $recurring->ends_on !== null && $next->isAfter($recurring->ends_on) ? null : $next,
        ]);
    }

    /**
     * @param  callable(RecurringEntry): mixed  $change
     */
    private function update(RecurringEntry $recurring, string $event, callable $change): RecurringEntry
    {
        return DB::transaction(function () use ($recurring, $event, $change): RecurringEntry {
            $recurring = $this->current($recurring);
            $change($recurring);
            $recurring->save();
            $this->audit->record($this->entity->id, "recurring_entry.{$event}", $recurring, ['name' => $recurring->name, 'next_on' => $recurring->next_on?->format('Y-m-d')]);

            return $recurring;
        });
    }

    /**
     * Read again under the ledger lock.
     */
    private function current(RecurringEntry $recurring): RecurringEntry
    {
        if ($recurring->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The recurring entry does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code, 'recurring_entry' => $recurring->id]);
        }

        $this->sequences->lockLedger($this->entity);

        return $this->sequences->lockRow($recurring);
    }
}
