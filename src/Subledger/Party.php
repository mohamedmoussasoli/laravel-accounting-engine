<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use MohamedMoussaSoli\Accounting\Contracts\AccountingParty;

/**
 * Points at a model of the host application without loading it, because it may
 * have been deleted since.
 */
final readonly class Party
{
    public function __construct(public string $type, public string $id) {}

    public static function of(Model $model): self
    {
        return new self($model->getMorphClass(), (string) $model->getKey());
    }

    /**
     * Enough of the model to point at it again.
     */
    public function reference(): Model
    {
        $model = $this->newModel();

        return $model->setAttribute($model->getKeyName(), $this->id);
    }

    /**
     * Its name for reports, or its key when it has none.
     */
    public function displayName(): string
    {
        $model = $this->newModel()->newQueryWithoutScopes()->find($this->id);

        return $model instanceof AccountingParty ? $model->accountingName() : class_basename($this->type)." #{$this->id}";
    }

    private function newModel(): Model
    {
        /** @var class-string<Model> $class */
        $class = Relation::getMorphedModel($this->type) ?? $this->type;

        return new $class;
    }
}
