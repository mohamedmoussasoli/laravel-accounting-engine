<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * A model of the host application, used as a party, a source and an owner.
 */
class Customer extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
