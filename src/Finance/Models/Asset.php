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
use MohamedMoussaSoli\Accounting\Closing\Spread;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\Assets\DepreciationMethod;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * A fixed asset, such as a machine. What it is worth is the sum of its
 * movements, see Assets::value().
 *
 * @property int $id
 * @property int $entity_id
 * @property string $number the one on its tag
 * @property string $name
 * @property string|null $category
 * @property int $account_id
 * @property int $depreciation_account_id where the depreciation adds up
 * @property int $expense_account_id
 * @property DepreciationMethod $method
 * @property Spread $spread
 * @property int|null $life in months, or in units
 * @property string|null $percent a year, of a declining balance
 * @property int $residual what is left at the end, in minor units of the base currency
 * @property CarbonImmutable $starts_on the first day that is depreciated here
 * @property CarbonImmutable|null $ends_on the last day of its life
 * @property array<string, string|array<string, int|string>> $dimensions
 * @property int $movement_count
 * @property CarbonImmutable|null $disposed_on also when it turned out never to have been bought
 * @property string|null $reference
 * @property string|null $memo
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property-read Account $account
 * @property-read Account $depreciationAccount
 * @property-read Account $expenseAccount
 * @property-read Collection<int, AssetMovement> $movements
 */
class Asset extends Model implements OwnsEntries
{
    protected $table = 'assets';

    protected function casts(): array
    {
        return [
            'method' => DepreciationMethod::class,
            'spread' => Spread::class,
            'life' => 'integer',
            'residual' => 'integer',
            'starts_on' => AsLedgerDate::class,
            'ends_on' => AsLedgerDate::class,
            'dimensions' => 'array',
            'movement_count' => 'integer',
            'disposed_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function depreciationAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'depreciation_account_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    /**
     * Everything that happened to it, in order. What was undone is still there.
     *
     * @return HasMany<AssetMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(AssetMovement::class)->orderBy('number');
    }

    /**
     * Its own record in the host application.
     *
     * @return MorphTo<BaseModel, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeInUse(Builder $query): void
    {
        $query->whereNull('disposed_on');
    }

    public function standsOn(JournalEntry $entry): bool
    {
        return $this->movements()->where('entry_id', $entry->id)->whereNull('undone_on')->exists();
    }
}
