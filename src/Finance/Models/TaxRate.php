<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;

/**
 * @property int $id
 * @property int $tax_id
 * @property CarbonImmutable $effective_on
 * @property string $percent
 */
class TaxRate extends Model
{
    protected $table = 'tax_rates';

    protected function casts(): array
    {
        return ['effective_on' => AsLedgerDate::class];
    }
}
