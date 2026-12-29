<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Facades;

use Illuminate\Support\Facades\Facade;
use MohamedMoussaSoli\Accounting\Accounting as Manager;

/**
 * @method static \MohamedMoussaSoli\Accounting\EntityAccounting createEntity(string $code, string $name, \MohamedMoussaSoli\Accounting\Core\Money\Currency|string $baseCurrency, ?\Illuminate\Database\Eloquent\Model $owner = null)
 * @method static \MohamedMoussaSoli\Accounting\EntityAccounting for(\Illuminate\Database\Eloquent\Model|string $entity)
 * @method static \MohamedMoussaSoli\Accounting\EntityAccounting current()
 * @method static \MohamedMoussaSoli\Accounting\Core\Features\FeatureRegistry features()
 *
 * @see Manager
 */
final class Accounting extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Manager::class;
    }
}
