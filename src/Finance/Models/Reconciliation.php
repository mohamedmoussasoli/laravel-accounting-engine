<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Finance\Banking\ReconciliationKind;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;

/**
 * Statement lines and journal lines that are the same money. Both sides add up
 * to the same amount.
 *
 * @property int $id
 * @property int $statement_id
 * @property ReconciliationKind $kind
 * @property string|null $created_by
 * @property-read BankStatement $statement
 * @property-read Collection<int, BankStatementLine> $statementLines
 * @property-read Collection<int, JournalLine> $journalLines
 */
class Reconciliation extends Model
{
    protected $table = 'reconciliations';

    protected function casts(): array
    {
        return ['kind' => ReconciliationKind::class];
    }

    /**
     * @return BelongsTo<BankStatement, $this>
     */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'statement_id');
    }

    /**
     * @return HasMany<BankStatementLine, $this>
     */
    public function statementLines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class)->orderBy('position');
    }

    /**
     * @return BelongsToMany<JournalLine, $this>
     */
    public function journalLines(): BelongsToMany
    {
        return $this->belongsToMany(JournalLine::class, (new ReconciledLine)->getTable(), 'reconciliation_id', 'line_id')->orderByPivot('id');
    }
}
