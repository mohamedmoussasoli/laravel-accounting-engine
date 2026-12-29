<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * Host keys are stored as text, so that integers, UUIDs and ULIDs all fit.
 * PostgreSQL refuses to compare text with an integer key and MySQL cannot use
 * the index for it, so this relation compares text with text.
 *
 * @template TDeclaringModel of Model
 *
 * @extends MorphMany<JournalEntry, TDeclaringModel>
 */
final class SourceEntries extends MorphMany
{
    public function getParentKey(): ?string
    {
        $key = parent::getParentKey();

        return $key === null ? null : (string) $key;
    }

    /**
     * @param  array<int, TDeclaringModel>  $models
     * @param  string|null  $key
     * @return array<int, int|string|null>
     */
    protected function getKeys(array $models, $key = null): array
    {
        return array_map(strval(...), parent::getKeys($models, $key));
    }

    protected function whereInMethod(Model $model, $key): string
    {
        return 'whereIn';
    }

    /**
     * @param  Builder<JournalEntry>  $query
     * @param  Builder<TDeclaringModel>  $parentQuery
     * @param  mixed  $columns
     * @return Builder<JournalEntry>
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): Builder
    {
        $type = DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb' ? 'char' : 'varchar';
        $grammar = $query->getQuery()->getGrammar();

        return $query
            ->select($columns)
            ->whereRaw(new Expression("cast({$grammar->wrap($this->getQualifiedParentKeyName())} as {$type}(64)) = {$grammar->wrap($this->getExistenceCompareKey())}"))
            ->where($query->qualifyColumn($this->getMorphType()), $this->morphClass);
    }
}
