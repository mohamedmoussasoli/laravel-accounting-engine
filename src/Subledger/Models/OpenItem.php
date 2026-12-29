<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

/**
 * What one line of a control account still has to be matched with. Together the
 * open items of a party explain its balance.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $line_id
 * @property int $account_id
 * @property string $party_type
 * @property string $party_id
 * @property Side $side
 * @property string $currency
 * @property int $amount in minor units
 * @property int $base_amount in minor units of the base currency
 * @property int $open_amount
 * @property int $open_base
 * @property CarbonImmutable $posted_on
 * @property CarbonImmutable $due_on
 * @property string|null $reference
 * @property-read Account $account
 * @property-read JournalLine $line
 */
class OpenItem extends Model
{
    public $timestamps = false;

    protected $table = 'open_items';

    protected function casts(): array
    {
        return [
            'side' => Side::class,
            'amount' => 'integer',
            'base_amount' => 'integer',
            'open_amount' => 'integer',
            'open_base' => 'integer',
            'posted_on' => AsLedgerDate::class,
            'due_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<JournalLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(JournalLine::class, 'line_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return MorphTo<BaseModel, $this>
     */
    public function party(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->where('open_amount', '>', 0)->orWhere('open_base', '>', 0));
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount, $this->currency);
    }

    public function openMoney(): Money
    {
        return Money::ofMinor($this->open_amount, $this->currency);
    }

    public function isOpen(): bool
    {
        return $this->open_amount > 0;
    }

    public function isUntouched(): bool
    {
        return $this->open_amount === $this->amount && $this->open_base === $this->base_amount;
    }
}
