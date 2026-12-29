<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * The part of a journal line that belongs to one dimension value. The side is
 * the side of the line.
 *
 * @property int $id
 * @property int $line_id
 * @property int $dimension_id
 * @property int $value_id
 * @property int $amount in minor units of the line's currency
 * @property int $base_amount in minor units of the base currency
 * @property-read Dimension $dimension
 * @property-read DimensionValue $value
 */
class LineDimension extends Model
{
    public $timestamps = false;

    protected $table = 'line_dimensions';

    protected function casts(): array
    {
        return ['amount' => 'integer', 'base_amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Dimension, $this>
     */
    public function dimension(): BelongsTo
    {
        return $this->belongsTo(Dimension::class);
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function value(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'value_id');
    }
}
