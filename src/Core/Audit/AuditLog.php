<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Audit;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;

final readonly class AuditLog
{
    public function __construct(private ActorResolver $actors) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(?int $entityId, string $event, Model $subject, array $payload = []): void
    {
        AuditEvent::query()->create([
            'entity_id' => $entityId,
            'event' => $event,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
            'actor_id' => $this->actors->actorId(),
            'payload' => $payload,
        ]);
    }
}
