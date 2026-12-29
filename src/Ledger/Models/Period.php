<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;

/**
 * @property int $id
 * @property int $entity_id
 * @property int $fiscal_year_id
 * @property int $number
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property bool $is_adjusting an extra period on the last day of the year
 * @property PeriodStatus $status
 * @property-read FiscalYear $fiscalYear
 */
class Period extends Model
{
    protected $table = 'periods';

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'starts_on' => AsLedgerDate::class,
            'ends_on' => AsLedgerDate::class,
            'is_adjusting' => 'boolean',
            'status' => PeriodStatus::class,
        ];
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function label(): string
    {
        $this->loadMissing('fiscalYear');

        return "{$this->fiscalYear->name}/{$this->number}";
    }
}
