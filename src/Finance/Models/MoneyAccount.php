<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccountKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * A cash box or a bank account, which holds one currency on a ledger account
 * of its own.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $account_id
 * @property MoneyAccountKind $kind
 * @property string $currency
 * @property string|null $bank
 * @property string|null $number
 * @property int|null $overdraft how far below zero it may go, in minor units, or null for no limit
 * @property-read Account $account
 */
class MoneyAccount extends Model
{
    protected $table = 'money_accounts';

    protected function casts(): array
    {
        return ['kind' => MoneyAccountKind::class, 'overdraft' => 'integer'];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function isBank(): bool
    {
        return $this->kind === MoneyAccountKind::Bank;
    }

    public function holds(): Currency
    {
        return Currency::of($this->currency);
    }
}
