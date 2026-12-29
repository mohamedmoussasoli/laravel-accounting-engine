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
use MohamedMoussaSoli\Accounting\Finance\Cheques\ChequeDirection;
use MohamedMoussaSoli\Accounting\Finance\Cheques\ChequeStatus;
use MohamedMoussaSoli\Accounting\Finance\OwnsEntries;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * A cheque and where it is now. What it settles is the payment behind it.
 *
 * @property int $id
 * @property int $entity_id
 * @property ChequeDirection $direction
 * @property ChequeStatus $status
 * @property string $number as printed on the cheque
 * @property string|null $bank the bank it is drawn on
 * @property CarbonImmutable $due_on
 * @property int $base_amount what it is carried at until it is paid
 * @property int $payment_id
 * @property int|null $endorsement_id the payment to the supplier it was passed on to
 * @property int|null $money_account_id where it is collected, or what it is drawn on
 * @property int|null $paid_entry_id the entry that moved its money, while it counts as paid
 * @property CarbonImmutable $changed_on when it got the status it has
 * @property string|null $live_key keeps the same cheque from being entered twice
 * @property-read Payment $payment
 * @property-read Payment|null $endorsement
 * @property-read MoneyAccount|null $moneyAccount
 * @property-read JournalEntry|null $paidEntry
 * @property-read Collection<int, ChequeEvent> $events
 */
class Cheque extends Model implements OwnsEntries
{
    protected $table = 'cheques';

    protected function casts(): array
    {
        return [
            'direction' => ChequeDirection::class,
            'status' => ChequeStatus::class,
            'due_on' => AsLedgerDate::class,
            'base_amount' => 'integer',
            'changed_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function endorsement(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'endorsement_id');
    }

    /**
     * @return BelongsTo<MoneyAccount, $this>
     */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function paidEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Everything that happened to it, in order.
     *
     * @return HasMany<ChequeEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ChequeEvent::class)->orderBy('id');
    }

    /**
     * Cheques whose money still has to move.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', ChequeStatus::open());
    }

    public function money(): Money
    {
        return $this->payment->money();
    }

    public function standsOn(JournalEntry $entry): bool
    {
        return $entry->id === $this->paid_entry_id;
    }
}
