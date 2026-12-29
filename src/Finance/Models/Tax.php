<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\HasTranslatedName;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $code
 * @property array<string, string> $name
 * @property bool $is_withheld kept back from a payment instead of added to a document
 * @property bool $is_included_in_base taxes after it are charged on top of it
 * @property string|null $sales_role the account role it is collected in, or null when it cannot be on a sale
 * @property string|null $purchase_role the account role it is recovered from, or null when it is part of the cost
 * @property bool $is_active
 */
class Tax extends Model
{
    use HasTranslatedName;

    protected $table = 'taxes';

    protected $attributes = ['is_withheld' => false, 'is_included_in_base' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_withheld' => 'boolean', 'is_included_in_base' => 'boolean', 'is_active' => 'boolean'];
    }

    /**
     * @return HasMany<TaxRate, $this>
     */
    public function rates(): HasMany
    {
        return $this->hasMany(TaxRate::class)->orderBy('effective_on');
    }
}
