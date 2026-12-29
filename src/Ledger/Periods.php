<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\FiscalYearOverlap;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidFiscalYear;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPeriodTransition;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodHasDrafts;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodNotFound;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodFrequency;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;
use MohamedMoussaSoli\Accounting\Ledger\Events\PeriodStatusChanged;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;

/**
 * The fiscal years and periods of one entity.
 */
final readonly class Periods
{
    private const int MAX_MONTHS = 18;

    public function __construct(private Entity $entity, private Sequences $sequences, private AuditLog $audit) {}

    /**
     * Creates the year with its periods, plus a last adjusting period on the
     * closing day.
     */
    public function createYear(
        DateTimeInterface|string $startsOn,
        int $months = 12,
        PeriodFrequency $frequency = PeriodFrequency::Monthly,
        ?string $name = null,
        PeriodStatus $status = PeriodStatus::Open,
    ): FiscalYear {
        $startsOn = LedgerDate::parse($startsOn);

        if ($startsOn->day > 28) {
            throw new InvalidFiscalYear('A fiscal year must start on day 1 to 28, so that every month has that day.');
        }

        if ($months < 1 || $months > self::MAX_MONTHS || $months % $frequency->months() !== 0) {
            throw new InvalidFiscalYear(
                'A fiscal year must have 1 to '.self::MAX_MONTHS.' months that divide evenly into its periods.',
                ['months' => $months, 'period_months' => $frequency->months()],
            );
        }

        $endsOn = $startsOn->addMonths($months)->subDay();
        $name ??= $startsOn->year === $endsOn->year ? (string) $startsOn->year : "{$startsOn->year}/{$endsOn->year}";

        return DB::transaction(function () use ($startsOn, $endsOn, $months, $frequency, $name, $status): FiscalYear {
            $this->sequences->lockLedger($this->entity);

            $clash = FiscalYear::query()
                ->where('entity_id', $this->entity->id)
                ->where(fn (Builder $query) => $query
                    ->where('name', $name)
                    ->orWhere(fn (Builder $query) => $query
                        ->where('starts_on', '<=', $endsOn->format('Y-m-d'))
                        ->where('ends_on', '>=', $startsOn->format('Y-m-d'))))
                ->sharedLock()
                ->first();

            if ($clash !== null) {
                throw new FiscalYearOverlap("Fiscal year [{$name}] clashes with [{$clash->name}].", ['year' => $name, 'existing' => $clash->name]);
            }

            $closed = FiscalYear::query()
                ->where('entity_id', $this->entity->id)
                ->where('starts_on', '>', $endsOn->format('Y-m-d'))
                ->whereNotNull('closed_at')
                ->sharedLock()
                ->first();

            if ($closed !== null) {
                throw new InvalidFiscalYear("A year before [{$closed->name}] would change it, and it is closed.", ['year' => $name, 'closed' => $closed->name]);
            }

            $year = FiscalYear::query()->create([
                'entity_id' => $this->entity->id,
                'name' => $name,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
            ]);

            $count = intdiv($months, $frequency->months());

            for ($index = 0; $index < $count; $index++) {
                $periodStart = $startsOn->addMonths($index * $frequency->months());
                $this->createPeriod($year, $index + 1, $periodStart, $periodStart->addMonths($frequency->months())->subDay(), false, $status);
            }

            $this->createPeriod($year, $count + 1, $endsOn, $endsOn, true, $status);
            $this->audit->record($this->entity->id, 'fiscal_year.created', $year, ['name' => $name]);

            return $year;
        });
    }

    /**
     * With $lock, the answer is current even inside an old MySQL snapshot.
     */
    public function on(DateTimeInterface|string $date, bool $adjusting = false, bool $lock = false): Period
    {
        $date = LedgerDate::parse($date)->format('Y-m-d');

        return Period::query()
            ->where('entity_id', $this->entity->id)
            ->where('is_adjusting', $adjusting)
            ->where('starts_on', '<=', $date)
            ->where('ends_on', '>=', $date)
            ->when($lock, fn (Builder $query) => $query->sharedLock())
            ->first()
            ?? throw new PeriodNotFound(
                "Entity [{$this->entity->code}] has no ".($adjusting ? 'adjusting ' : '')."period on {$date}.",
                ['entity' => $this->entity->code, 'date' => $date, 'adjusting' => $adjusting],
            );
    }

    /**
     * The day itself while its period is open, or else today.
     */
    public function openDay(CarbonImmutable $date, bool $adjusting = false, bool $allowSoftClosed = false): CarbonImmutable
    {
        return $this->on($date, $adjusting)->status->accepts($allowSoftClosed) ? $date : LedgerDate::today();
    }

    /**
     * Opens a future or soft closed period. A closed one needs reopen().
     */
    public function open(Period $period): Period
    {
        return $this->change($period, PeriodStatus::Open, from: [PeriodStatus::Future, PeriodStatus::SoftClosed]);
    }

    /**
     * Only entries that explicitly allow it can still be posted.
     */
    public function softClose(Period $period): Period
    {
        return $this->change($period, PeriodStatus::SoftClosed);
    }

    public function close(Period $period): Period
    {
        return $this->change($period, PeriodStatus::Closed);
    }

    public function reopen(Period $period, string $reason): Period
    {
        if (trim($reason) === '') {
            throw new InvalidPeriodTransition('Give a reason for reopening a closed period.');
        }

        return $this->change($period, PeriodStatus::Open, from: [PeriodStatus::Closed], reason: $reason);
    }

    /**
     * @param  list<PeriodStatus>|null  $from
     */
    private function change(Period $period, PeriodStatus $next, ?array $from = null, ?string $reason = null): Period
    {
        if ($period->entity_id !== $this->entity->id) {
            throw new EntityMismatch("The period does not belong to entity [{$this->entity->code}].", ['entity' => $this->entity->code]);
        }

        return DB::transaction(function () use ($period, $next, $from, $reason): Period {
            // The same lock posting takes, so an entry is either in before the
            // period closes or refused after it.
            $this->sequences->lockLedger($this->entity);

            $period = Period::query()->lockForUpdate()->findOrFail($period->id);
            $previous = $period->status;

            if (! $previous->canBecome($next) || ($from !== null && ! in_array($previous, $from, true))) {
                throw new InvalidPeriodTransition(
                    "Period [{$period->label()}] cannot go from {$previous->value} to {$next->value} this way.",
                    ['period' => $period->label(), 'from' => $previous->value, 'to' => $next->value],
                );
            }

            if (FiscalYear::query()->sharedLock()->findOrFail($period->fiscal_year_id)->isClosed()) {
                throw new InvalidPeriodTransition(
                    "Period [{$period->label()}] belongs to a closed fiscal year. Reopen the year first.",
                    ['period' => $period->label()],
                );
            }

            if ($next === PeriodStatus::Closed) {
                $this->assertNoDrafts($period);
            }

            $period->update(['status' => $next]);

            $this->audit->record($this->entity->id, 'period.status_changed', $period, [
                'from' => $previous->value,
                'to' => $next->value,
                'reason' => $reason,
            ]);

            event(new PeriodStatusChanged($period, $previous));

            return $period;
        });
    }

    private function assertNoDrafts(Period $period): void
    {
        // Counted here because PostgreSQL cannot lock the rows of an aggregate.
        $drafts = count(JournalEntry::query()
            ->where('entity_id', $this->entity->id)
            ->where('status', '!=', EntryStatus::Posted)
            ->where('is_adjusting', $period->is_adjusting)
            ->whereBetween('entry_date', [$period->starts_on->format('Y-m-d'), $period->ends_on->format('Y-m-d')])
            ->sharedLock()
            ->get(['id']));

        if ($drafts > 0) {
            throw new PeriodHasDrafts(
                "Period [{$period->label()}] still has {$drafts} draft entries. Post or delete them first.",
                ['period' => $period->label(), 'drafts' => $drafts],
            );
        }
    }

    private function createPeriod(
        FiscalYear $year,
        int $number,
        CarbonImmutable $startsOn,
        CarbonImmutable $endsOn,
        bool $adjusting,
        PeriodStatus $status,
    ): void {
        Period::query()->create([
            'entity_id' => $this->entity->id,
            'fiscal_year_id' => $year->id,
            'number' => $number,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'is_adjusting' => $adjusting,
            'status' => $status,
        ]);
    }
}
