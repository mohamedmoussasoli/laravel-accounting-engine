<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Models;

use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\HasTranslatedName;

/**
 * A book of entries with its own numbering.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $code
 * @property array<string, string> $name
 */
class Journal extends Model
{
    use HasTranslatedName;

    protected $table = 'journals';
}
