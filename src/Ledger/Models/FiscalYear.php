<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable|null $closed_at when its profit went to retained earnings
 * @property-read Collection<int, Period> $periods
 */
class FiscalYear extends Model
{
    protected $table = 'fiscal_years';

    protected function casts(): array
    {
        return ['starts_on' => AsLedgerDate::class, 'ends_on' => AsLedgerDate::class, 'closed_at' => 'immutable_datetime'];
    }

    /**
     * @return HasMany<Period, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(Period::class)->orderBy('number');
    }

    /**
     * The entry that moved its profit to retained earnings. A year without
     * revenue and expenses closes without one.
     */
    public function closingEntry(): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('entity_id', $this->entity_id)
            ->where('type', EntryType::Closing)
            ->where('source_type', $this->getMorphClass())
            ->where('source_id', (string) $this->id)
            ->whereDoesntHave('reversal')
            ->first();
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }
}
