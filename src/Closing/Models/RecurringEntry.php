<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use MohamedMoussaSoli\Accounting\Closing\Frequency;
use MohamedMoussaSoli\Accounting\Contracts\Planned;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * An entry that comes back, such as the rent. Every day it falls on gets an
 * entry of its own.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property string $journal
 * @property string|null $memo
 * @property string|null $rate_type
 * @property bool $allow_control_accounts
 * @property list<array{side: string, role: string|null, account_id: int|null, amount: string, currency: string, party: array{string, string}|null, description: string|null, dimensions: array<string, string|array<string, int|string>>, due_days: int|null, reference: string|null, context: array<string, string>}> $lines
 * @property Frequency $frequency
 * @property int $every 3 with a monthly frequency is once in a quarter
 * @property bool $as_draft
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property int $passed how many of its days were posted or skipped
 * @property CarbonImmutable|null $next_on null when it is finished
 * @property bool $is_paused
 * @property string|null $planned_by who last decided what it posts
 */
class RecurringEntry extends Model implements Planned
{
    protected $table = 'recurring_entries';

    protected function casts(): array
    {
        return [
            'allow_control_accounts' => 'boolean',
            'lines' => 'array',
            'frequency' => Frequency::class,
            'every' => 'integer',
            'as_draft' => 'boolean',
            'starts_on' => AsLedgerDate::class,
            'ends_on' => AsLedgerDate::class,
            'passed' => 'integer',
            'next_on' => AsLedgerDate::class,
            'is_paused' => 'boolean',
        ];
    }

    public function plannedBy(): ?string
    {
        return $this->planned_by;
    }

    /**
     * What it posted so far, drafts and reversals included.
     *
     * @return Builder<JournalEntry>
     */
    public function entries(): Builder
    {
        return JournalEntry::query()
            ->where('entity_id', $this->entity_id)
            ->where('source_type', $this->getMorphClass())
            ->where('source_id', (string) $this->id)
            ->orderBy('entry_date')
            ->orderBy('id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeDue(Builder $query, CarbonImmutable $until): void
    {
        $query->where('is_paused', false)->where('next_on', '<=', $until->format('Y-m-d'));
    }
}
