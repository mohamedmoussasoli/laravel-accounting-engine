<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * A foreign balance whose books no longer say what it is worth. Debits are
 * positive.
 */
final readonly class RevaluedBalance
{
    /**
     * @param  ExchangeRate|null  $rate  null when nothing is left but a base value
     */
    public function __construct(
        public Account $account,
        public Money $amount,
        public Money $booked,
        public Money $worth,
        public ?ExchangeRate $rate,
        public ?string $partyType = null,
        public ?string $partyId = null,
    ) {}

    /**
     * Above zero for a gain.
     */
    public function difference(): Money
    {
        return $this->worth->minus($this->booked);
    }
}
