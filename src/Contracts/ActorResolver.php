<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

interface ActorResolver
{
    /**
     * The identifier of whoever is acting now, or null for the system.
     */
    public function actorId(): ?string;
}
