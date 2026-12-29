<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests\Support;

use MohamedMoussaSoli\Accounting\Contracts\AccountingParty;

/**
 * A party that knows its own name.
 *
 * @property string $name
 */
final class Supplier extends Customer implements AccountingParty
{
    protected $table = 'customers';

    public function accountingName(): string
    {
        return $this->name;
    }
}
