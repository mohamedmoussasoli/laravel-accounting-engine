<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Consolidation;

use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * What one company adds to the group.
 */
final readonly class GroupPart
{
    /**
     * @param  array<int, Money>  $amounts  debits less credits by account id of the parent. Together they are zero
     * @param  Money  $othersProfit  the part of its profit that belongs to other owners
     */
    public function __construct(public Entity $entity, public array $amounts, public Money $othersProfit) {}
}
