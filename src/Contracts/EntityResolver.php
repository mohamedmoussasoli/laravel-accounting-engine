<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Knows which company the current request, job or tenant works for.
 */
interface EntityResolver
{
    /**
     * @return Model|string|null an entity, its code, or the host model that owns it
     */
    public function current(): Model|string|null;
}
