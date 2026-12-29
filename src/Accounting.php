<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\EntityResolver;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureRegistry;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Exceptions\EntityNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidEntity;

final readonly class Accounting
{
    public function __construct(private Container $container, private AuditLog $audit, private FeatureRegistry $features) {}

    /**
     * Sets up a company with its default journal, and nothing else.
     *
     * @param  Model|null  $owner  the host application's company or tenant, to look the entity up by
     */
    public function createEntity(string $code, string $name, Currency|string $baseCurrency, ?Model $owner = null): EntityAccounting
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$/D', $code) !== 1) {
            throw new InvalidEntity("[{$code}] is not a valid entity code.", ['entity' => $code]);
        }

        if ($owner !== null && $owner->getKey() === null) {
            throw new InvalidEntity('The owner of an entity must be saved first.');
        }

        if (Entity::query()->where('code', $code)->exists() || ($owner !== null && $this->ownedBy($owner) !== null)) {
            throw new InvalidEntity("Entity [{$code}] or its owner already has books.", ['entity' => $code]);
        }

        return DB::transaction(function () use ($code, $name, $baseCurrency, $owner): EntityAccounting {
            $entity = Entity::query()->create([
                'code' => $code,
                'name' => $name,
                'base_currency' => Currency::of($baseCurrency)->code,
                'owner_type' => $owner?->getMorphClass(),
                'owner_id' => $owner === null ? null : (string) $owner->getKey(),
            ]);

            $this->audit->record($entity->id, 'entity.created', $entity, ['code' => $code, 'base_currency' => $entity->base_currency]);

            $accounting = $this->for($entity);
            $accounting->journals()->create((string) config('accounting.entries.default_journal'), ['en' => 'General journal', 'ar' => 'اليومية العامة']);

            return $accounting;
        });
    }

    /**
     * @param  Model|string  $entity  an entity, its code, or the host model that owns it
     */
    public function for(Model|string $entity): EntityAccounting
    {
        $found = match (true) {
            $entity instanceof Entity => $entity,
            $entity instanceof Model => $this->ownedBy($entity),
            default => Entity::query()->where('code', $entity)->first(),
        };

        if ($found === null) {
            $label = $entity instanceof Model ? $entity->getMorphClass().':'.$entity->getKey() : $entity;

            throw new EntityNotFound("No accounting entity found for [{$label}].", ['entity' => $label]);
        }

        return $this->container->make(EntityAccounting::class, ['entity' => $found]);
    }

    /**
     * The books of the company the application is working for right now.
     */
    public function current(): EntityAccounting
    {
        return $this->for($this->container->make(EntityResolver::class)->current()
            ?? throw new EntityNotFound('There is no current accounting entity.'));
    }

    public function features(): FeatureRegistry
    {
        return $this->features;
    }

    private function ownedBy(Model $owner): ?Entity
    {
        return Entity::query()
            ->where('owner_type', $owner->getMorphClass())
            ->where('owner_id', (string) $owner->getKey())
            ->first();
    }
}
