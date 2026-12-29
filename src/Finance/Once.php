<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\IdempotencyConflict;

/**
 * Runs an operation under the ledger lock, and only once for every
 * idempotency key.
 */
final readonly class Once
{
    public function __construct(private Entity $entity, private Sequences $sequences) {}

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model  what the operation creates
     * @param  Closure(): T  $write
     * @return T
     */
    public function run(string $model, ?string $key, string $fingerprint, Closure $write): Model
    {
        try {
            return DB::transaction(function () use ($model, $key, $fingerprint, $write): Model {
                $this->sequences->lockLedger($this->entity);

                return $this->existing($model, $key, $fingerprint) ?? $write();
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Another process was first, but this transaction has an older
            // snapshot and could not see it.
            return $this->existing($model, $key, $fingerprint, lock: true) ?? throw $exception;
        }
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T|null
     */
    private function existing(string $model, ?string $key, string $fingerprint, bool $lock = false): ?Model
    {
        if ($key === null) {
            return null;
        }

        $existing = $model::query()
            ->where('entity_id', $this->entity->id)
            ->where('idempotency_key', $key)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($existing !== null && $existing->getAttribute('fingerprint') !== $fingerprint) {
            throw new IdempotencyConflict("The idempotency key [{$key}] was already used for something else.", ['key' => $key]);
        }

        return $existing;
    }
}
