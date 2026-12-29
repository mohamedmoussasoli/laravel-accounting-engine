<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Balances;

use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * The balance of an account, positive on the account's normal side.
 */
final readonly class Balance
{
    /**
     * @param  array<string, Money>  $byCurrency  the balance held in each currency
     */
    public function __construct(public Money $base, public array $byCurrency) {}

    public function in(Currency|string $currency): Money
    {
        $currency = Currency::of($currency);

        return $this->byCurrency[$currency->code] ?? Money::zero($currency);
    }
}
