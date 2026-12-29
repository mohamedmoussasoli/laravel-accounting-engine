<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * @property int $id
 * @property int $document_id
 * @property int $position
 * @property int $account_id
 * @property string $description
 * @property string $quantity
 * @property string $unit_price
 * @property int $discount its own discount and its share of the document's, in minor units
 * @property int $net in minor units
 * @property int $tax in minor units
 */
class DocumentLine extends Model
{
    public $timestamps = false;

    protected $table = 'document_lines';

    protected function casts(): array
    {
        return ['position' => 'integer', 'discount' => 'integer', 'net' => 'integer', 'tax' => 'integer'];
    }
}
