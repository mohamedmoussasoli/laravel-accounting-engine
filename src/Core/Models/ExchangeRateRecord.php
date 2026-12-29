<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Models;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;

/**
 * The rate is text because SQLite turns decimals into floats, and it is never
 * summed in SQL. An entity_id of 0 means the rate is shared by all entities:
 * a NULL would escape the unique index.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $from_currency
 * @property string $to_currency
 * @property string $type
 * @property CarbonImmutable $effective_on
 * @property string $rate
 * @property string $source
 */
class ExchangeRateRecord extends Model
{
    public const int SHARED = 0;

    protected $table = 'exchange_rates';

    protected function casts(): array
    {
        return ['effective_on' => AsLedgerDate::class];
    }
}
