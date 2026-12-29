<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyLocked;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * The base currency is what every stored base amount is measured in.
 */
final class EntityGuard
{
    public function updating(Entity $entity): void
    {
        if ($entity->isDirty('base_currency') && JournalEntry::query()->where('entity_id', $entity->id)->exists()) {
            throw new CurrencyLocked(
                "Entity [{$entity->code}] already has entries, so its base currency cannot change.",
                ['entity' => $entity->code],
            );
        }
    }
}
