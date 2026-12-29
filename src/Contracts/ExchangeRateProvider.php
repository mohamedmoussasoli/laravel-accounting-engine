<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;

interface ExchangeRateProvider
{
    /**
     * The latest quote for exactly this pair and type, dated on or before $on
     * and, when given, on or after $notBefore. Inverse and cross rates are
     * derived by the package.
     */
    public function find(
        Entity $entity,
        Currency $from,
        Currency $to,
        string $type,
        CarbonImmutable $on,
        ?CarbonImmutable $notBefore,
    ): ?ExchangeRate;
}
