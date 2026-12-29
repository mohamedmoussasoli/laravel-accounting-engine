<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\HasTranslatedName;
use MohamedMoussaSoli\Accounting\Ledger\AccountGuard;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;

/**
 * @property int $id
 * @property int $entity_id
 * @property int|null $parent_id
 * @property string $code
 * @property array<string, string> $name
 * @property AccountType $type
 * @property Side $normal_side
 * @property string|null $currency the only currency accepted, or null for any
 * @property bool $is_group only groups the accounts below it
 * @property bool $is_control balances must be explained by a party ledger
 * @property bool $is_monetary revalued when exchange rates move
 * @property bool $is_active
 */
class Account extends Model
{
    use HasTranslatedName;

    protected $table = 'accounts';

    protected $attributes = [
        'is_group' => false,
        'is_control' => false,
        'is_monetary' => false,
        'is_active' => true,
    ];

    protected static function booted(): void
    {
        static::saving(fn (self $account) => app(AccountGuard::class)->saving($account));
        static::deleting(fn (self $account) => app(AccountGuard::class)->deleting($account));
    }

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'normal_side' => Side::class,
            'is_group' => 'boolean',
            'is_control' => 'boolean',
            'is_monetary' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('code');
    }

    /**
     * @return HasMany<JournalLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /**
     * @return HasMany<AccountRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(AccountRole::class);
    }
}
