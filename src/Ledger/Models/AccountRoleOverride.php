<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $role
 * @property array<string, string> $conditions
 * @property string $conditions_key
 * @property int $account_id
 * @property-read Account $account
 */
class AccountRoleOverride extends Model
{
    protected $table = 'account_role_overrides';

    protected function casts(): array
    {
        return ['conditions' => 'array'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
