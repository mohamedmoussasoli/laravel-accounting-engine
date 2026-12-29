<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanMovementKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * One change of what a loan still owes. The amounts are signed, in minor units.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $loan_id
 * @property int $number
 * @property LoanMovementKind $kind
 * @property CarbonImmutable $happened_on
 * @property int $principal
 * @property int $base_principal
 * @property int $accrued interest that waits to be paid
 * @property int $base_accrued
 * @property int $interest how much of the interest of the plan it paid
 * @property array{method: string, percent: string|null, every: int}|null $former_terms
 * @property string|null $reference
 * @property string|null $memo
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $idempotency_key
 * @property string|null $fingerprint
 * @property int|null $entry_id
 * @property CarbonImmutable|null $undone_on
 * @property-read Loan $loan
 * @property-read JournalEntry|null $entry
 */
class LoanMovement extends Model
{
    protected $table = 'loan_movements';

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'kind' => LoanMovementKind::class,
            'happened_on' => AsLedgerDate::class,
            'principal' => 'integer',
            'base_principal' => 'integer',
            'accrued' => 'integer',
            'base_accrued' => 'integer',
            'interest' => 'integer',
            'former_terms' => 'array',
            'undone_on' => AsLedgerDate::class,
        ];
    }

    /**
     * @return BelongsTo<Loan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Its own record in the host application.
     *
     * @return MorphTo<BaseModel, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
