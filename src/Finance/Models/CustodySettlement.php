<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * What an employee did with the money of a custody. Amounts are in minor units
 * of the custody's currency.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $custody_id
 * @property string $number
 * @property CarbonImmutable $settled_on
 * @property int $spent
 * @property int $returned what came back unspent
 * @property int $reimbursed what the employee had paid on top and got back
 * @property string|null $reference
 * @property string|null $memo
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property int|null $entry_id
 * @property CarbonImmutable|null $voided_on
 * @property-read Custody $custody
 * @property-read JournalEntry $entry
 */
class CustodySettlement extends Model implements OwnsEntries
{
    protected $table = 'custody_settlements';

    protected function casts(): array
    {
        return [
            'settled_on' => AsLedgerDate::class,
            'spent' => 'integer',
            'returned' => 'integer',
            'reimbursed' => 'integer',
            'voided_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<Custody, $this>
     */
    public function custody(): BelongsTo
    {
        return $this->belongsTo(Custody::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    /**
     * @return MorphTo<BaseModel, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function isVoided(): bool
    {
        return $this->voided_on !== null;
    }

    public function standsOn(JournalEntry $entry): bool
    {
        return ! $this->isVoided();
    }
}
