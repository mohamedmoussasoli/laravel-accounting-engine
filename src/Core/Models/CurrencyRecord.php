<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Models;

use Illuminate\Support\Carbon;

/**
 * The decimals a currency had when it was first used.
 *
 * @property string $code
 * @property int $minor_units
 * @property Carbon $created_at
 */
class CurrencyRecord extends Model
{
    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'currencies';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['minor_units' => 'integer'];
    }
}
