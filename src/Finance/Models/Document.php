<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\DocumentKind;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * An issued invoice, bill, credit note or debit note. Drafts belong to the
 * host application.
 *
 * @property int $id
 * @property int $entity_id
 * @property DocumentKind $kind
 * @property string $number
 * @property string $party_type
 * @property string $party_id
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable $due_on when the last installment is due
 * @property string $currency
 * @property string $exchange_rate
 * @property bool $prices_include_tax
 * @property int $net in minor units
 * @property int $tax in minor units
 * @property int $total in minor units
 * @property int $credited what notes took back, in minor units
 * @property int|null $original_id
 * @property string|null $reference the supplier's own number, for a purchase
 * @property string|null $reference_key
 * @property string|null $memo
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property int|null $entry_id
 * @property CarbonImmutable|null $voided_on
 * @property-read JournalEntry $entry
 * @property-read self|null $original
 */
class Document extends Model implements OwnsEntries
{
    protected $table = 'documents';

    protected $attributes = ['credited' => 0];

    protected function casts(): array
    {
        return [
            'kind' => DocumentKind::class,
            'issued_on' => AsLedgerDate::class,
            'due_on' => AsLedgerDate::class,
            'prices_include_tax' => 'boolean',
            'net' => 'integer',
            'tax' => 'integer',
            'total' => 'integer',
            'credited' => 'integer',
            'voided_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return HasMany<DocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(DocumentLine::class)->orderBy('position');
    }

    /**
     * @return HasMany<DocumentTax, $this>
     */
    public function taxes(): HasMany
    {
        return $this->hasMany(DocumentTax::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_id');
    }

    /**
     * @return MorphTo<BaseModel, $this>
     */
    public function party(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<BaseModel, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function netMoney(): Money
    {
        return Money::ofMinor($this->net, $this->currency);
    }

    public function taxMoney(): Money
    {
        return Money::ofMinor($this->tax, $this->currency);
    }

    public function totalMoney(): Money
    {
        return Money::ofMinor($this->total, $this->currency);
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
