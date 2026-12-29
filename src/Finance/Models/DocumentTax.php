<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Model;

/**
 * @property int $id
 * @property int $document_id
 * @property int $tax_id
 * @property string $percent
 * @property bool $is_recoverable
 * @property int $taxable in minor units
 * @property int $amount in minor units
 * @property int $base_taxable in minor units of the base currency
 * @property int $base_amount as posted, in minor units of the base currency
 * @property-read Tax $tax
 */
class DocumentTax extends Model
{
    public $timestamps = false;

    protected $table = 'document_taxes';

    protected function casts(): array
    {
        return ['is_recoverable' => 'boolean', 'taxable' => 'integer', 'amount' => 'integer', 'base_taxable' => 'integer', 'base_amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Tax, $this>
     */
    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }
}
