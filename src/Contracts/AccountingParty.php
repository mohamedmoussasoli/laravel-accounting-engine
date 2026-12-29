<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

/**
 * Optional. Any model can be a party; one that implements this also shows up
 * with a name in statements and reports.
 */
interface AccountingParty
{
    public function accountingName(): string;
}
