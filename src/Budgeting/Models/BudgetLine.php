<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;

/**
 * What one account, and one cost center when it is given, may use in a period.
 *
 * @property int $id
 * @property int $budget_id
 * @property int $account_id a group stands for everything below it
 * @property int|null $value_id a dimension value, with everything below it, or null for the whole account
 * @property int $period_id
 * @property int $amount in minor units of the base currency
 * @property-read Account $account
 * @property-read DimensionValue|null $value
 */
class BudgetLine extends Model
{
    public $timestamps = false;

    protected $table = 'budget_lines';

    protected function casts(): array
    {
        return ['value_id' => 'integer', 'amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function value(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class);
    }
}
