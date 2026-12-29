<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Models;

use Illuminate\Database\Eloquent\Relations\MorphTo;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;

/**
 * A company: one set of books with one base currency.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $base_currency
 * @property string|null $owner_type
 * @property string|null $owner_id
 */
class Entity extends Model
{
    protected $table = 'entities';

    public function baseCurrency(): Currency
    {
        return Currency::of($this->base_currency);
    }

    /**
     * The host application's own company or tenant model.
     *
     * @return MorphTo<\Illuminate\Database\Eloquent\Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }
}
