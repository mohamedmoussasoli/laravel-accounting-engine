<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Models;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $feature
 * @property bool $enabled
 */
class FeatureSetting extends Model
{
    protected $table = 'feature_settings';

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
