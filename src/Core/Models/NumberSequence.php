<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Models;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $key
 * @property int $value
 */
class NumberSequence extends Model
{
    public $timestamps = false;

    protected $table = 'number_sequences';

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}
