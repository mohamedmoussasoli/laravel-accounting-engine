<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $role
 * @property int $account_id
 * @property-read Account $account
 */
class AccountRole extends Model
{
    protected $table = 'account_roles';

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
