<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;

/**
 * @property int $id
 * @property int $statement_id
 * @property int $position
 * @property CarbonImmutable $booked_on
 * @property int $amount in minor units, above zero for money in
 * @property string|null $description
 * @property string|null $reference
 * @property int|null $reconciliation_id
 * @property-read BankStatement $statement
 * @property-read Reconciliation|null $reconciliation
 */
class BankStatementLine extends Model
{
    public $timestamps = false;

    protected $table = 'bank_statement_lines';

    protected function casts(): array
    {
        return ['position' => 'integer', 'booked_on' => AsLedgerDate::class, 'amount' => 'integer'];
    }

    /**
     * @return BelongsTo<BankStatement, $this>
     */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'statement_id');
    }

    /**
     * @return BelongsTo<Reconciliation, $this>
     */
    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(Reconciliation::class);
    }

    public function money(): Money
    {
        return Money::ofMinor($this->amount, $this->statement->moneyAccount->currency);
    }
}
