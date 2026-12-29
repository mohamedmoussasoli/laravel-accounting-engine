<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Money moved between two cash boxes or bank accounts of the entity.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $number
 * @property int $from_id
 * @property int $to_id
 * @property int $amount what was sent, in minor units of the sender's currency
 * @property int $base_amount what it was worth when it was sent
 * @property int $fee on top of the amount, in the sender's currency
 * @property int|null $received in the receiver's currency, or null while it is on its way
 * @property CarbonImmutable $sent_on
 * @property CarbonImmutable|null $arrived_on
 * @property string|null $reference
 * @property string|null $memo
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property int|null $entry_id
 * @property int|null $arrival_entry_id its own entry, when it did not arrive at once
 * @property CarbonImmutable|null $voided_on
 * @property-read MoneyAccount $from
 * @property-read MoneyAccount $to
 * @property-read JournalEntry $entry
 * @property-read JournalEntry|null $arrivalEntry
 */
class Transfer extends Model implements OwnsEntries
{
    protected $table = 'transfers';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'base_amount' => 'integer',
            'fee' => 'integer',
            'received' => 'integer',
            'sent_on' => AsLedgerDate::class,
            'arrived_on' => AsLedgerDate::class,
            'voided_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<MoneyAccount, $this>
     */
    public function from(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'from_id');
    }

    /**
     * @return BelongsTo<MoneyAccount, $this>
     */
    public function to(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'to_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function arrivalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'arrival_entry_id');
    }

    /**
     * @return MorphTo<BaseModel, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInTransit(Builder $query): void
    {
        $query->whereNull('arrived_on')->whereNull('voided_on');
    }

    public function sentMoney(): Money
    {
        return Money::ofMinor($this->amount, $this->from->currency);
    }

    public function receivedMoney(): ?Money
    {
        return $this->received === null ? null : Money::ofMinor($this->received, $this->to->currency);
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
