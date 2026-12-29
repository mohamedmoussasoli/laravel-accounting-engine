<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Audit;

use Illuminate\Contracts\Auth\Factory;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;

final readonly class AuthActorResolver implements ActorResolver
{
    public function __construct(private Factory $auth) {}

    public function actorId(): ?string
    {
        $id = $this->auth->guard()->id();

        return $id === null ? null : (string) $id;
    }
}
