<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $event
 * @property array<string, mixed> $definition
 */
class PostingRuleRecord extends Model
{
    protected $table = 'posting_rules';

    protected function casts(): array
    {
        return ['definition' => 'array'];
    }
}
