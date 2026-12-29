<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Support;

use MohamedMoussaSoli\Accounting\Contracts\EntityResolver;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Exceptions\EntityNotFound;

/**
 * For applications with one company. With more, the choice cannot be guessed.
 */
final class SingleEntityResolver implements EntityResolver
{
    public function current(): ?Entity
    {
        $entities = Entity::query()->orderBy('id')->limit(2)->get();

        if ($entities->count() > 1) {
            throw new EntityNotFound('There are several accounting entities. Set accounting.entity_resolver to pick the current one.');
        }

        return $entities->first();
    }
}
