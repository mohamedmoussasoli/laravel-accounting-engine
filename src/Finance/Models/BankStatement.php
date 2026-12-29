<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;

/**
 * What the bank says happened on an account in some days. Balances are in
 * minor units of the account's currency.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $money_account_id
 * @property string|null $reference
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property int $opening_balance
 * @property int $closing_balance
 * @property CarbonImmutable|null $completed_on when it was reconciled in full
 * @property-read MoneyAccount $moneyAccount
 * @property-read Collection<int, BankStatementLine> $lines
 * @property-read Collection<int, Reconciliation> $reconciliations
 */
class BankStatement extends Model
{
    protected $table = 'bank_statements';

    protected function casts(): array
    {
        return [
            'starts_on' => AsLedgerDate::class,
            'ends_on' => AsLedgerDate::class,
            'opening_balance' => 'integer',
            'closing_balance' => 'integer',
            'completed_on' => AsLedgerDate::class,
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
     * @return HasMany<BankStatementLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class, 'statement_id')->orderBy('position')->chaperone('statement');
    }

    /**
     * @return HasMany<Reconciliation, $this>
     */
    public function reconciliations(): HasMany
    {
        return $this->hasMany(Reconciliation::class, 'statement_id')->orderBy('id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeIncomplete(Builder $query): void
    {
        $query->whereNull('completed_on');
    }

    public function openingMoney(): Money
    {
        return Money::ofMinor($this->opening_balance, $this->moneyAccount->currency);
    }

    public function closingMoney(): Money
    {
        return Money::ofMinor($this->closing_balance, $this->moneyAccount->currency);
    }

    public function isComplete(): bool
    {
        return $this->completed_on !== null;
    }
}
