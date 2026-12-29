<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\HasTranslatedName;

/**
 * Something entries are analysed by besides the account: a cost center, a
 * branch, a project.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $code
 * @property array<string, string> $name
 */
class Dimension extends Model
{
    use HasTranslatedName;

    protected $table = 'dimensions';

    /**
     * @return HasMany<DimensionValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(DimensionValue::class)->orderBy('code');
    }
}
