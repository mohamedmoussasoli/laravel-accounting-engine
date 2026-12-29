<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Totals;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * What an account holds in one currency. A control account has one for every
 * party.
 */
final readonly class Holding
{
    public function __construct(
        public Account $account,
        public Currency $currency,
        public Totals $totals,
        public ?string $partyType = null,
        public ?string $partyId = null,
    ) {}
}
