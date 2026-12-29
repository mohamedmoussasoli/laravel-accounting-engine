<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $party_type
 * @property string $party_id
 * @property int $base_amount in minor units of the base currency
 */
class CreditLimit extends Model
{
    protected $table = 'credit_limits';

    protected function casts(): array
    {
        return ['base_amount' => 'integer'];
    }
}
