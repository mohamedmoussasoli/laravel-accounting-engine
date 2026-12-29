<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * A debit item matched with a credit item of the same party and account.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $debit_item_id
 * @property int $credit_item_id
 * @property int $amount in minor units of the items' currency
 * @property int $debit_base what the amount was worth on the debit item
 * @property int $credit_base what the amount was worth on the credit item
 * @property CarbonImmutable $settled_on
 * @property CarbonImmutable|null $undone_on
 * @property int|null $exchange_entry_id books the difference between the two bases
 * @property int|null $transfer_entry_id moved one of the items to the account of the other
 * @property string|null $created_by
 * @property-read OpenItem $debitItem
 * @property-read OpenItem $creditItem
 * @property-read JournalEntry|null $exchangeEntry
 * @property-read JournalEntry|null $transferEntry
 */
class Settlement extends Model
{
    protected $table = 'settlements';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'debit_base' => 'integer',
            'credit_base' => 'integer',
            'settled_on' => AsLedgerDate::class,
            'undone_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<OpenItem, $this>
     */
    public function debitItem(): BelongsTo
    {
        return $this->belongsTo(OpenItem::class, 'debit_item_id');
    }

    /**
     * @return BelongsTo<OpenItem, $this>
     */
    public function creditItem(): BelongsTo
    {
        return $this->belongsTo(OpenItem::class, 'credit_item_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function exchangeEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'exchange_entry_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function transferEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'transfer_entry_id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('undone_on');
    }

    public function isActive(): bool
    {
        return $this->undone_on === null;
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount, $this->debitItem->currency);
    }
}
