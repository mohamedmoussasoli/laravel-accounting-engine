<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

final readonly class DepreciationCharge
{
    /**
     * @param  CarbonImmutable  $day  the last one it covers
     */
    public function __construct(public CarbonImmutable $day, public Money $amount) {}
}
