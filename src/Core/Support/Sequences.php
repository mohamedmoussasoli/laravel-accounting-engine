<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Support;

use Illuminate\Database\Eloquent\Builder;
use LogicException;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Models\NumberSequence;
use MohamedMoussaSoli\Accounting\Exceptions\OutdatedRecord;

final class Sequences
{
    /** Counts the entries of an entity in the order they were posted. */
    public const string POSTED = 'posted';

    private const string LEDGER_LOCK = 'ledger';

    /**
     * Serializes every change to one entity's ledger until the surrounding
     * transaction ends.
     *
     * The lock is taken by an UPDATE on a row nothing else references, so it
     * works on SQLite too and cannot deadlock with foreign key checks. Call it
     * before anything else in the transaction: on MySQL the first plain read
     * fixes the snapshot, and it should show what the previous holder of the
     * lock did. The host may have started the transaction earlier, so anything
     * decided after this call must still come from a locking read.
     *
     * Such a read must find its row. MySQL locks the gap around a row that does
     * not exist, and two entities that then insert into it are a deadlock. So
     * look for the row without a lock first, and leave duplicates that the
     * snapshot hides to a unique index.
     */
    public function lockLedger(Entity $entity): void
    {
        $this->assertInTransaction();

        // The row exists since the entity was created.
        if ($this->sequence($entity, self::LEDGER_LOCK)->increment('value') === 0) {
            $this->next($entity, self::LEDGER_LOCK);
        }
    }

    /**
     * Locks a row and returns it as it is now. When the host started its
     * transaction before the row was last changed, whatever came with that
     * change is hidden from it, so nothing right can follow.
     *
     * @template T of Model
     *
     * @param  T  $row
     * @return T
     */
    public function lockRow(Model $row): Model
    {
        $this->assertInTransaction();
        $seen = $row::query()->whereKey($row->getKey())->firstOrFail();
        $row = $row::query()->whereKey($row->getKey())->lockForUpdate()->firstOrFail();

        return $seen->getRawOriginal() === $row->getRawOriginal() ? $row : throw new OutdatedRecord(
            'This was changed by somebody else in the meantime. Try again.',
            ['type' => $row->getMorphClass(), 'id' => $row->getKey()],
        );
    }

    /**
     * Has no gaps, because a rollback returns the number.
     */
    public function next(Entity $entity, string $key): int
    {
        $sequence = $this->started($entity, $key);
        (clone $sequence)->increment('value');

        return $sequence->firstOrFail()->value;
    }

    /**
     * The last number that was given out, or zero. It is never out of date.
     */
    public function last(Entity $entity, string $key): int
    {
        return $this->started($entity, $key)->lockForUpdate()->firstOrFail()->value;
    }

    /**
     * @return Builder<NumberSequence>
     */
    private function started(Entity $entity, string $key): Builder
    {
        $this->assertInTransaction();
        $sequence = $this->sequence($entity, $key);

        if ((clone $sequence)->doesntExist()) {
            NumberSequence::query()->insertOrIgnore(['entity_id' => $entity->id, 'key' => $key, 'value' => 0]);
        }

        return $sequence;
    }

    /**
     * @return Builder<NumberSequence>
     */
    private function sequence(Entity $entity, string $key): Builder
    {
        return NumberSequence::query()->where('entity_id', $entity->id)->where('key', $key);
    }

    private function assertInTransaction(): void
    {
        if (NumberSequence::query()->getConnection()->transactionLevel() === 0) {
            throw new LogicException('A sequence can only be used inside a database transaction.');
        }
    }
}
