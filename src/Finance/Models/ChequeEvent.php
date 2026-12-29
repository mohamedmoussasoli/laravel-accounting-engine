<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Finance\Cheques\ChequeStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * @property int $id
 * @property int $cheque_id
 * @property ChequeStatus $status what it became
 * @property CarbonImmutable $happened_on
 * @property int|null $entry_id
 * @property string|null $created_by
 * @property-read JournalEntry|null $entry
 */
class ChequeEvent extends Model
{
    protected $table = 'cheque_events';

    protected function casts(): array
    {
        return ['status' => ChequeStatus::class, 'happened_on' => AsLedgerDate::class];
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'entry_id');
    }
}
