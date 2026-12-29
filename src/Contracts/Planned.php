<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

/**
 * A source whose entries were planned by a person, such as a recurring entry.
 * They need approval like any other manual entry, though nobody is there when
 * they are made.
 */
interface Planned
{
    /**
     * Who decided what is posted, as given by the ActorResolver.
     */
    public function plannedBy(): ?string;
}
