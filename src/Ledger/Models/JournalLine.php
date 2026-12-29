<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\ImmutableEntry;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;

/**
 * Amounts are integers in minor units: debit and credit in the line's currency,
 * base_debit and base_credit in the entity's base currency.
 *
 * @property int $id
 * @property int $entry_id
 * @property int $line_no
 * @property int $account_id
 * @property string $currency
 * @property int $debit
 * @property int $credit
 * @property int $base_debit
 * @property int $base_credit
 * @property string $exchange_rate
 * @property CarbonImmutable $rate_date
 * @property string $rate_source
 * @property string|null $party_type
 * @property string|null $party_id
 * @property CarbonImmutable|null $due_on
 * @property string|null $reference the number of the document behind the line
 * @property string|null $description
 * @property-read JournalEntry $entry
 * @property-read Account $account
 * @property-read Collection<int, LineDimension> $dimensions
 */
class JournalLine extends Model
{
    public $timestamps = false;

    protected $table = 'journal_lines';

    protected static function booted(): void
    {
        $guard = function (self $line): void {
            if (JournalEntry::query()->whereKey($line->entry_id)->posted()->exists()) {
                throw new ImmutableEntry(
                    'The lines of a posted entry cannot change. Reverse the entry instead.',
                    ['entry' => $line->entry_id],
                );
            }
        };

        static::saving($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'debit' => 'integer',
            'credit' => 'integer',
            'base_debit' => 'integer',
            'base_credit' => 'integer',
            'rate_date' => AsLedgerDate::class,
            'due_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return MorphTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function party(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<LineDimension, $this>
     */
    public function dimensions(): HasMany
    {
        return $this->hasMany(LineDimension::class, 'line_id')->orderBy('id');
    }

    public function side(): Side
    {
        return $this->debit > 0 || $this->base_debit > 0 ? Side::Debit : Side::Credit;
    }

    public function money(): Money
    {
        return Money::ofMinor($this->debit + $this->credit, $this->currency);
    }

    public function baseMoney(): Money
    {
        return Money::ofMinor($this->base_debit + $this->base_credit, $this->entry->base_currency);
    }
}
