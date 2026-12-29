<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Approvals\Models;

use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $actor_id as given by the ActorResolver
 * @property int|null $up_to in minor units of the base currency, or null for any amount
 */
class Approver extends Model
{
    protected $table = 'approvers';

    protected function casts(): array
    {
        return ['up_to' => 'integer'];
    }
}
