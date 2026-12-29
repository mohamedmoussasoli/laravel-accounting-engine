<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\Assets\MovementKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * One change of what an asset is worth. The amounts are signed, in minor units.
 *
 * @property int $id
 * @property int $asset_id
 * @property int $number
 * @property MovementKind $kind
 * @property CarbonImmutable $happened_on
 * @property string $currency what the amount is in
 * @property int $amount what the asset account got
 * @property int $cost the same in the base currency
 * @property int $depreciation added to what was depreciated so far
 * @property int $surplus what a revaluation added to equity, or below zero to the expenses
 * @property int $units
 * @property int|null $entry_id null when it was in the books already, or too small for them
 * @property CarbonImmutable|null $undone_on
 * @property-read JournalEntry|null $entry
 */
class AssetMovement extends Model
{
    protected $table = 'asset_movements';

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'kind' => MovementKind::class,
            'happened_on' => AsLedgerDate::class,
            'amount' => 'integer',
            'cost' => 'integer',
            'depreciation' => 'integer',
            'surplus' => 'integer',
            'units' => 'integer',
            'undone_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
