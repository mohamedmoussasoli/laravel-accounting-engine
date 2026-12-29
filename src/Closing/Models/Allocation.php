<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Contracts\Planned;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Ledger\Models\Dimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;

/**
 * How shared costs reach the cost centers that caused them.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property int $dimension_id
 * @property int|null $from_value_id where the costs were posted, or null for costs without a value
 * @property string|null $planned_by who last decided what it posts
 * @property-read Dimension $dimension
 * @property-read DimensionValue|null $fromValue
 * @property-read Collection<int, AllocationAccount> $accounts
 * @property-read Collection<int, AllocationTarget> $targets
 */
class Allocation extends Model implements Planned
{
    protected $table = 'allocations';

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
    public function fromValue(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class);
    }

    /**
     * @return HasMany<AllocationAccount, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(AllocationAccount::class)->orderBy('id');
    }

    /**
     * @return HasMany<AllocationTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(AllocationTarget::class)->orderBy('id');
    }

    public function plannedBy(): ?string
    {
        return $this->planned_by;
    }
}
