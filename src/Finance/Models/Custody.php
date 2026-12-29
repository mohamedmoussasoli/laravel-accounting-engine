<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;

/**
 * Money given to an employee, to spend for the entity or as an advance.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $number
 * @property string $party_type
 * @property string $party_id
 * @property int $money_account_id where the money came from
 * @property int $amount in minor units of that account's currency
 * @property CarbonImmutable $given_on
 * @property CarbonImmutable $due_on when it should be settled
 * @property string|null $reference
 * @property string|null $memo
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property int|null $entry_id
 * @property CarbonImmutable|null $voided_on
 * @property-read MoneyAccount $moneyAccount
 * @property-read JournalEntry $entry
 * @property-read Collection<int, CustodySettlement> $settlements
 */
class Custody extends Model implements OwnsEntries
{
    protected $table = 'custodies';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'given_on' => AsLedgerDate::class,
            'due_on' => AsLedgerDate::class,
            'voided_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<MoneyAccount, $this>
     */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    /**
     * @return HasMany<CustodySettlement, $this>
     */
    public function settlements(): HasMany
    {
        return $this->hasMany(CustodySettlement::class)->orderBy('id');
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

    /**
     * What the employee still has to account for.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOutstanding(Builder $query): void
    {
        $lines = JournalLine::query()->whereIn('id', OpenItem::query()->open()->select('line_id'));

        $query->whereNull('voided_on')->whereIn('entry_id', $lines->select('entry_id'));
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount, $this->moneyAccount->currency);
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
