<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\ImmutableEntry;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;

/**
 * A posted entry never changes. Whether it was reversed is known from the
 * entry that points back to it.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $journal_id
 * @property int|null $period_id
 * @property string|null $number
 * @property int|null $posting_order the order of posting within the entity
 * @property string|null $sequence_key
 * @property int|null $sequence_value
 * @property CarbonImmutable $entry_date
 * @property bool $is_adjusting
 * @property EntryType $type
 * @property EntryStatus $status
 * @property string|null $memo
 * @property string $base_currency
 * @property int $total in minor units of the base currency
 * @property int|null $reversal_of_id
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $source_event what happened to the source
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property string|null $created_by
 * @property string|null $submitted_by who asked for approval
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $approved_by null when it needed no approval
 * @property string|null $posted_by
 * @property CarbonImmutable|null $posted_at
 * @property-read Entity $entity
 * @property-read Journal $journal
 * @property-read Period|null $period
 * @property-read Collection<int, JournalLine> $lines
 */
class JournalEntry extends Model
{
    protected $table = 'journal_entries';

    protected static function booted(): void
    {
        $guard = function (self $entry): void {
            if ($entry->getRawOriginal('status') === EntryStatus::Posted->value) {
                throw new ImmutableEntry(
                    "Entry [{$entry->number}] is posted and cannot change. Reverse it instead.",
                    ['entry' => $entry->id],
                );
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return [
            'posting_order' => 'integer',
            'sequence_value' => 'integer',
            'entry_date' => AsLedgerDate::class,
            'is_adjusting' => 'boolean',
            'type' => EntryType::class,
            'status' => EntryStatus::class,
            'total' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'posted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /**
     * @return BelongsTo<Journal, $this>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }

    /**
     * @return BelongsTo<Period, $this>
     */
    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    /**
     * @return HasMany<JournalLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'entry_id')->orderBy('line_no')->chaperone('entry');
    }

    /**
     * The host application's document behind this entry.
     *
     * @return MorphTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    /**
     * @return HasOne<self, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePosted(Builder $query): void
    {
        $query->where('status', EntryStatus::Posted);
    }

    public function isPosted(): bool
    {
        return $this->status === EntryStatus::Posted;
    }

    public function isReversed(): bool
    {
        return $this->reversal()->exists();
    }

    public function totalMoney(): Money
    {
        return Money::ofMinor($this->total, $this->base_currency);
    }
}
