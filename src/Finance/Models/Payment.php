<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Finance\PaymentKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Money that came in from, or went out to, a customer or a supplier.
 *
 * @property int $id
 * @property int $entity_id
 * @property PaymentKind $kind
 * @property string $number
 * @property string $party_type
 * @property string $party_id
 * @property int $account_id the cash or bank account
 * @property CarbonImmutable $paid_on
 * @property string $currency
 * @property int $amount what the cash or bank account moved, in minor units
 * @property int $settled_amount the amount plus its deductions, in minor units
 * @property string|null $reference
 * @property string|null $memo
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property int|null $entry_id
 * @property CarbonImmutable|null $voided_on
 * @property-read Account $account
 * @property-read JournalEntry $entry
 */
class Payment extends Model implements OwnsEntries
{
    protected $table = 'payments';

    protected function casts(): array
    {
        return [
            'kind' => PaymentKind::class,
            'paid_on' => AsLedgerDate::class,
            'amount' => 'integer',
            'settled_amount' => 'integer',
            'voided_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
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

    public function money(): Money
    {
        return Money::ofMinor($this->amount, $this->currency);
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
