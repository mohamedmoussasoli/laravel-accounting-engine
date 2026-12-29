<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Approvals\Models;

use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * Entries above this amount need approval.
 *
 * @property int $id
 * @property int $entity_id
 * @property int|null $journal_id null for every journal without a rule of its own
 * @property int $above in minor units of the base currency
 */
class ApprovalRule extends Model
{
    protected $table = 'approval_rules';

    protected function casts(): array
    {
        return ['above' => 'integer'];
    }
}
