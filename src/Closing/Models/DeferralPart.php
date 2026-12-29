<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * What one month gets of a deferral.
 *
 * @property int $id
 * @property int $deferral_id
 * @property int $number
 * @property CarbonImmutable $falls_on
 * @property int $amount in minor units of the deferral's currency
 * @property int|null $base_amount in minor units of the base currency
 * @property int|null $entry_id null until it was posted, and again when its draft is deleted
 * @property-read Deferral $deferral
 * @property-read JournalEntry|null $entry
 */
class DeferralPart extends Model
{
    public $timestamps = false;

    protected $table = 'deferral_parts';

    protected function casts(): array
    {
        return ['number' => 'integer', 'falls_on' => AsLedgerDate::class, 'amount' => 'integer', 'base_amount' => 'integer', 'entry_id' => 'integer'];
    }

    /**
     * @return BelongsTo<Deferral, $this>
     */
    public function deferral(): BelongsTo
    {
        return $this->belongsTo(Deferral::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Not in the ledger: never posted, still a draft, or reversed.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOutstanding(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('entry_id')
            ->orWhereHas('entry', fn (Builder $query) => $query->where('status', '!=', EntryStatus::Posted)->orWhereHas('reversal')));
    }
}
