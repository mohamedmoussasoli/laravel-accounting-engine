<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * A dimension that every line of an account must have.
 *
 * @property int $id
 * @property int $account_id
 * @property int $dimension_id
 * @property-read Dimension $dimension
 */
class AccountDimension extends Model
{
    public $timestamps = false;

    protected $table = 'account_dimensions';

    /**
     * @return BelongsTo<Dimension, $this>
     */
    public function dimension(): BelongsTo
    {
        return $this->belongsTo(Dimension::class);
    }
}
