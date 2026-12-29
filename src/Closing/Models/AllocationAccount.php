<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * @property int $id
 * @property int $allocation_id
 * @property int $account_id a group stands for everything below it
 * @property-read Account $account
 */
class AllocationAccount extends Model
{
    public $timestamps = false;

    protected $table = 'allocation_accounts';

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
