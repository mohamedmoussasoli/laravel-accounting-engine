<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * What one entry did to one account in one currency.
 */
final readonly class EntryActivity
{
    /**
     * @param  Money  $net  debits less credits in the base currency
     * @param  bool  $isValueOnly  whether only the value changed, and no money moved
     */
    public function __construct(public int $entryId, public int $accountId, public string $currency, public Money $net, public bool $isValueOnly) {}
}
