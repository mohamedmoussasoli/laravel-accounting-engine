<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Consolidation\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\AsLedgerDate;

/**
 * A company that is part of a group, or the books that hold its eliminations.
 *
 * @property int $id
 * @property int $parent_id
 * @property int $entity_id
 * @property string $percent how much of it belongs to the group
 * @property CarbonImmutable|null $acquired_on null for the books with eliminations
 * @property int $cost what the group paid for it, in minor units of the parent's base currency
 * @property array<array-key, string> $accounts codes of the parent's accounts, by its own codes, where they differ
 * @property-read Entity $entity
 */
class GroupMember extends Model
{
    protected $table = 'group_members';

    protected function casts(): array
    {
        return [
            'acquired_on' => AsLedgerDate::class,
            'cost' => 'integer',
            'accounts' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Entity, $this>
     */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }
}
