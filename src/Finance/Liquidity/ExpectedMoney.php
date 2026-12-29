<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Liquidity;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * Money that should come in, or go out when it is negative.
 */
final readonly class ExpectedMoney
{
    /**
     * @param  Money  $money  in its own currency
     * @param  Money  $value  in the base currency
     */
    public function __construct(public LiquiditySource $source, public string $name, public CarbonImmutable $dueOn, public Money $money, public Money $value) {}
}
