<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Closing\DeferralKind;
use MohamedMoussaSoli\Accounting\Closing\Spread;
use MohamedMoussaSoli\Accounting\Contracts\Planned;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * An amount that belongs to several months, such as a year of insurance.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property DeferralKind $kind
 * @property Spread $spread
 * @property int $account_id the expense or revenue account
 * @property int $holding_account_id the balance sheet account in between
 * @property string $currency
 * @property int $amount in minor units of the currency
 * @property int|null $base_amount in minor units of the base currency, or null when every day has its own rate
 * @property array<string, string|array<string, int|string>> $dimensions
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property bool $is_stopped
 * @property string|null $planned_by who last decided what it posts
 * @property-read Account $account
 * @property-read Account $holdingAccount
 * @property-read Collection<int, DeferralPart> $parts
 */
class Deferral extends Model implements Planned
{
    protected $table = 'deferrals';

    protected function casts(): array
    {
        return [
            'kind' => DeferralKind::class,
            'spread' => Spread::class,
            'amount' => 'integer',
            'base_amount' => 'integer',
            'dimensions' => 'array',
            'starts_on' => AsLedgerDate::class,
            'ends_on' => AsLedgerDate::class,
            'is_stopped' => 'boolean',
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
    public function holdingAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'holding_account_id');
    }

    /**
     * @return HasMany<DeferralPart, $this>
     */
    public function parts(): HasMany
    {
        return $this->hasMany(DeferralPart::class)->orderBy('number');
    }

    public function plannedBy(): ?string
    {
        return $this->planned_by;
    }
}
