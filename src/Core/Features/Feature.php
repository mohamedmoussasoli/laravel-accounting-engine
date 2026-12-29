<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Features;

use Closure;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;

/**
 * An optional part of the package that each entity can turn on or off.
 */
final readonly class Feature
{
    /**
     * @param  list<string|list<string>>  $requires  a nested list means any one of them is enough
     * @param  (Closure(Entity): ?string)|null  $blocker  the reason it cannot be disabled now, or null
     */
    public function __construct(
        public string $key,
        public array $requires = [],
        public bool $enabledByDefault = false,
        public ?Closure $blocker = null,
    ) {}
}
