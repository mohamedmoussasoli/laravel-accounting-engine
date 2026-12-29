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
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanKind;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanMethod;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Money that is paid back in installments. What is left of it is the sum of its
 * movements, see Loans::state().
 *
 * @property int $id
 * @property int $entity_id
 * @property string $number
 * @property string $name
 * @property LoanKind $kind
 * @property int $account_id
 * @property int $accrued_account_id where interest waits that was not paid yet
 * @property int $interest_account_id
 * @property string $currency
 * @property int $amount in minor units
 * @property LoanMethod $method
 * @property string|null $percent a year
 * @property int $every months between two installments
 * @property array<string, string|array<string, int|string>> $dimensions of the interest
 * @property int $movement_count
 * @property CarbonImmutable|null $settled_on when nothing was left of it
 * @property-read Account $account
 * @property-read Account $accruedAccount
 * @property-read Account $interestAccount
 * @property-read Collection<int, LoanMovement> $movements
 * @property-read Collection<int, LoanInstallment> $installments
 */
class Loan extends Model implements OwnsEntries
{
    protected $table = 'loans';

    protected function casts(): array
    {
        return [
            'kind' => LoanKind::class,
            'amount' => 'integer',
            'method' => LoanMethod::class,
            'every' => 'integer',
            'dimensions' => 'array',
            'movement_count' => 'integer',
            'settled_on' => AsLedgerDate::class,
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
    public function accruedAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'accrued_account_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function interestAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'interest_account_id');
    }

    /**
     * Everything that happened to it, in order. What was undone is still there.
     *
     * @return HasMany<LoanMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(LoanMovement::class)->orderBy('number');
    }

    /**
     * The plan as it is now, also what was paid of it.
     *
     * @return HasMany<LoanInstallment, $this>
     */
    public function installments(): HasMany
    {
        return $this->hasMany(LoanInstallment::class)->whereNull('replaced_by')->orderBy('due_on');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeUnsettled(Builder $query): void
    {
        $query->whereNull('settled_on');
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount, $this->currency);
    }

    public function standsOn(JournalEntry $entry): bool
    {
        return $this->movements()->where('entry_id', $entry->id)->whereNull('undone_on')->exists();
    }
}
