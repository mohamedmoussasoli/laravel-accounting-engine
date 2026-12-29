<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * What moved on one account in one period and currency. A cache of the journal
 * lines that only the ledger writer may touch.
 *
 * @property int $id
 * @property int $account_id
 * @property int $period_id
 * @property string $currency
 * @property int $debit
 * @property int $credit
 * @property int $base_debit
 * @property int $base_credit
 */
class AccountBalance extends Model
{
    public $timestamps = false;

    protected $table = 'account_balances';

    protected function casts(): array
    {
        return ['debit' => 'integer', 'credit' => 'integer', 'base_debit' => 'integer', 'base_credit' => 'integer'];
    }
}
