<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

use MohamedMoussaSoli\Accounting\Core\Models\Entity;

/**
 * Something else that must agree with the ledger, checked by accounting:verify.
 */
interface LedgerCheck
{
    /**
     * @return list<string> one message per problem, empty when all is well
     */
    public function problems(Entity $entity): array;
}
