<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\HasTranslatedName;

/**
 * @property int $id
 * @property int $dimension_id
 * @property int|null $parent_id
 * @property string $code
 * @property array<string, string> $name
 * @property bool $is_group only groups the values below it
 * @property bool $is_active
 * @property-read Dimension $dimension
 */
class DimensionValue extends Model
{
    use HasTranslatedName;

    protected $table = 'dimension_values';

    protected $attributes = ['is_group' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_group' => 'boolean', 'is_active' => 'boolean'];
    }

    /**
     * @return BelongsTo<Dimension, $this>
     */
    public function dimension(): BelongsTo
    {
        return $this->belongsTo(Dimension::class);
    }
}
