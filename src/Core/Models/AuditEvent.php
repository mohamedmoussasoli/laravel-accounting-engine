<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Models;

use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $entity_id
 * @property string $event
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $actor_id
 * @property array<string, mixed> $payload
 * @property Carbon $created_at
 */
class AuditEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'audit_events';

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
