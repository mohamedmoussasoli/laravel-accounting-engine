<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;

/**
 * @property int $id
 * @property int $allocation_id
 * @property int $value_id
 * @property string $ratio
 * @property-read DimensionValue $value
 */
class AllocationTarget extends Model
{
    public $timestamps = false;

    protected $table = 'allocation_targets';

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function value(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class);
    }
}
