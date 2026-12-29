<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * A journal line that the bank has confirmed. No line can be confirmed twice.
 *
 * @property int $id
 * @property int $reconciliation_id
 * @property int $line_id
 */
class ReconciledLine extends Model
{
    public $timestamps = false;

    protected $table = 'reconciled_lines';
}
