<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionInUse;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionRequired;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\Dimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;
use MohamedMoussaSoli\Accounting\Ledger\Posting\DimensionShare;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PreparedLine;

/**
 * What the entries of one entity are analysed by, such as cost centers.
 */
final readonly class Dimensions
{
    private const array EDITABLE = ['code', 'name', 'parent_id', 'is_group', 'is_active'];

    public function __construct(
        private Entity $entity,
        private ChartOfAccounts $accounts,
        private Sequences $sequences,
        private AuditLog $audit,
    ) {}

    /**
     * @param  array<string, string>|string  $name
     */
    public function create(string $code, array|string $name): Dimension
    {
        $this->assertCode($code, '/^[a-z][a-z0-9_]{0,49}$/D');

        return DB::transaction(function () use ($code, $name): Dimension {
            $this->sequences->lockLedger($this->entity);

            if ($this->find($code) !== null) {
                throw new InvalidDimension("Dimension [{$code}] already exists.", ['dimension' => $code]);
            }

            $dimension = Dimension::query()->create(['entity_id' => $this->entity->id, 'code' => $code, 'name' => $name]);
            $this->audit->record($this->entity->id, 'dimension.created', $dimension, ['code' => $code]);

            return $dimension;
        });
    }

    /**
     * @param  array<string, string>|string  $name
     */
    public function addValue(
        Dimension|string $dimension,
        string $code,
        array|string $name,
        DimensionValue|string|null $parent = null,
        bool $group = false,
    ): DimensionValue {
        $dimension = $this->resolve($dimension);
        $this->assertCode($code, '/^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$/D');

        return DB::transaction(function () use ($dimension, $code, $name, $parent, $group): DimensionValue {
            $this->sequences->lockLedger($this->entity);
            $this->assertValueCodeIsFree($dimension, $code);

            $value = new DimensionValue([
                'dimension_id' => $dimension->id,
                'parent_id' => $parent === null ? null : $this->value($dimension, $parent)->id,
                'code' => $code,
                'name' => $name,
                'is_group' => $group,
            ]);

            $this->assertParentFits($value);
            $value->save();
            $this->audit->record($this->entity->id, 'dimension_value.created', $value, ['dimension' => $dimension->code, 'code' => $code]);

            return $value;
        });
    }

    /**
     * @param  array<string, mixed>  $changes  columns of the value
     */
    public function updateValue(Dimension|string $dimension, DimensionValue|string $value, array $changes): DimensionValue
    {
        $unknown = array_diff(array_keys($changes), self::EDITABLE);

        if ($unknown !== []) {
            throw new InvalidDimension('These attributes of a dimension value cannot be edited: '.implode(', ', $unknown).'.');
        }

        $dimension = $this->resolve($dimension);

        return DB::transaction(function () use ($dimension, $value, $changes): DimensionValue {
            $this->sequences->lockLedger($this->entity);

            $value = $this->fresh($dimension, $value)->fill($changes);

            if ($value->isDirty('code')) {
                $this->assertCode($value->code, '/^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$/D');
                $this->assertValueCodeIsFree($dimension, $value->code);
            }

            if ($value->isDirty('is_group') && ($this->isUsed($value) || $this->hasChildren($value))) {
                throw new DimensionInUse("[{$value->code}] is in use, so it cannot change between a group and a value.", ['value' => $value->code]);
            }

            $this->assertParentFits($value);
            $value->save();

            if ($value->wasChanged()) {
                $this->audit->record($this->entity->id, 'dimension_value.updated', $value, ['dimension' => $dimension->code, 'changes' => $changes]);
            }

            return $value;
        });
    }

    public function deleteValue(Dimension|string $dimension, DimensionValue|string $value): void
    {
        $dimension = $this->resolve($dimension);

        DB::transaction(function () use ($dimension, $value): void {
            $this->sequences->lockLedger($this->entity);
            $value = $this->fresh($dimension, $value);

            if ($this->isUsed($value) || $this->hasChildren($value)) {
                throw new DimensionInUse("[{$value->code}] is in use and cannot be deleted. Deactivate it instead.", ['value' => $value->code]);
            }

            $value->delete();
            $this->audit->record($this->entity->id, 'dimension_value.deleted', $value, ['dimension' => $dimension->code, 'code' => $value->code]);
        });
    }

    /**
     * From now on, every line of the account must name a value.
     */
    public function require(Account|string $account, Dimension|string $dimension): void
    {
        $this->changeRequirement($account, $dimension, true);
    }

    public function makeOptional(Account|string $account, Dimension|string $dimension): void
    {
        $this->changeRequirement($account, $dimension, false);
    }

    public function find(string $code): ?Dimension
    {
        return Dimension::query()->where('entity_id', $this->entity->id)->where('code', $code)->first();
    }

    public function resolve(Dimension|string $dimension): Dimension
    {
        if (is_string($dimension)) {
            return $this->find($dimension) ?? throw new DimensionNotFound(
                "Entity [{$this->entity->code}] has no dimension [{$dimension}].",
                ['entity' => $this->entity->code, 'dimension' => $dimension],
            );
        }

        if ($dimension->entity_id !== $this->entity->id) {
            throw new EntityMismatch(
                "Dimension [{$dimension->code}] does not belong to entity [{$this->entity->code}].",
                ['entity' => $this->entity->code, 'dimension' => $dimension->code],
            );
        }

        return $dimension;
    }

    public function value(Dimension|string $dimension, DimensionValue|string $value): DimensionValue
    {
        $dimension = $this->resolve($dimension);

        $found = $value instanceof DimensionValue
            ? ($value->dimension_id === $dimension->id ? $value : null)
            : DimensionValue::query()->where('dimension_id', $dimension->id)->where('code', $value)->first();

        $code = $value instanceof DimensionValue ? $value->code : $value;

        return $found ?? throw new DimensionNotFound(
            "Dimension [{$dimension->code}] has no value [{$code}].",
            ['dimension' => $dimension->code, 'value' => $code],
        );
    }

    /**
     * Parents come before their children.
     *
     * @return list<array{value: DimensionValue, level: int}>
     */
    public function tree(Dimension|string $dimension): array
    {
        $byParent = DimensionValue::query()
            ->where('dimension_id', $this->resolve($dimension)->id)
            ->orderBy('code')
            ->get()
            ->groupBy(fn (DimensionValue $value): int => (int) $value->parent_id);

        $walk = function (int $parentId, int $level) use (&$walk, $byParent): array {
            $nodes = [];

            foreach ($byParent->get($parentId, []) as $value) {
                array_push($nodes, ['value' => $value, 'level' => $level], ...$walk($value->id, $level + 1));
            }

            return $nodes;
        };

        return $walk(0, 0);
    }

    /**
     * The ids of a value and everything below it.
     *
     * @return non-empty-list<int>
     */
    public function branch(DimensionValue $value): array
    {
        $ids = [$value->id];
        $parents = $ids;

        while ($parents !== []) {
            /** @var list<int> $parents */
            $parents = DimensionValue::query()->whereIn('parent_id', $parents)->pluck('id')->all();
            array_push($ids, ...$parents);
        }

        return $ids;
    }

    /**
     * Splits a line over the values it names, without losing a minor unit.
     *
     * @param  array<string, string|array<string, int|string>>  $wanted  by dimension code: one value code, or ratios by value code
     * @return list<DimensionShare>
     */
    public function split(array $wanted, Money $money, Money $base): array
    {
        $shares = [];

        foreach ($wanted as $code => $ratios) {
            $dimension = $this->resolve($code);

            if ($ratios === []) {
                throw new InvalidDimension("Dimension [{$code}] needs at least one value.", ['dimension' => $code]);
            }

            // PHP turns codes such as "100" into integer keys.
            $ratios = is_array($ratios) ? $ratios : [$ratios => 1];
            $amounts = $money->allocate($ratios);
            $baseAmounts = $base->allocate($ratios);

            foreach (array_keys($ratios) as $valueCode) {
                $value = $this->value($dimension, (string) $valueCode);

                if (! $amounts[$valueCode]->isZero() || ! $baseAmounts[$valueCode]->isZero()) {
                    $shares[] = new DimensionShare($dimension->id, $value->id, $amounts[$valueCode], $baseAmounts[$valueCode]);
                }
            }
        }

        return $shares;
    }

    /**
     * Checked under the ledger lock, because a draft may be older than the rules.
     *
     * @param  list<PreparedLine>  $lines
     */
    public function assertUsable(array $lines): void
    {
        $valueIds = array_merge(...array_map(
            fn (PreparedLine $line): array => array_map(fn (DimensionShare $share): int => $share->valueId, $line->shares),
            $lines,
        ));

        foreach (DimensionValue::query()->whereIn('id', array_unique($valueIds))->orderBy('id')->sharedLock()->get() as $value) {
            if ($value->is_group || ! $value->is_active) {
                $reason = $value->is_group ? 'is a group' : 'is inactive';

                throw new InvalidDimension("Dimension value [{$value->code}] {$reason} and cannot be posted to.", ['value' => $value->code]);
            }
        }

        $required = AccountDimension::query()
            ->with('dimension')
            ->whereIn('account_id', array_unique(array_map(fn (PreparedLine $line): int => $line->account->id, $lines)))
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->groupBy('account_id');

        foreach ($lines as $line) {
            $given = array_map(fn (DimensionShare $share): int => $share->dimensionId, $line->shares);

            foreach ($required->get($line->account->id, []) as $requirement) {
                if (! in_array($requirement->dimension_id, $given, true)) {
                    throw new DimensionRequired(
                        "Account [{$line->account->code}] needs a [{$requirement->dimension->code}] on every line.",
                        ['account' => $line->account->code, 'dimension' => $requirement->dimension->code],
                    );
                }
            }
        }
    }

    private function changeRequirement(Account|string $account, Dimension|string $dimension, bool $isRequired): void
    {
        $account = $this->accounts->resolve($account);
        $dimension = $this->resolve($dimension);

        if ($account->is_group) {
            throw new InvalidDimension("Group account [{$account->code}] has no lines to analyse.", ['account' => $account->code]);
        }

        DB::transaction(function () use ($account, $dimension, $isRequired): void {
            $this->sequences->lockLedger($this->entity);

            $key = ['account_id' => $account->id, 'dimension_id' => $dimension->id];
            $isRequired
                ? AccountDimension::query()->firstOrCreate($key)
                : AccountDimension::query()->where($key)->delete();

            $this->audit->record(
                $this->entity->id,
                $isRequired ? 'dimension.required' : 'dimension.made_optional',
                $dimension,
                ['account' => $account->code, 'dimension' => $dimension->code],
            );
        });
    }

    private function assertCode(string $code, string $pattern): void
    {
        if (preg_match($pattern, $code) !== 1) {
            throw new InvalidDimension("[{$code}] is not a valid dimension code.", ['code' => $code]);
        }
    }

    private function assertValueCodeIsFree(Dimension $dimension, string $code): void
    {
        if (DimensionValue::query()->where('dimension_id', $dimension->id)->where('code', $code)->exists()) {
            throw new InvalidDimension("Dimension [{$dimension->code}] already has a value [{$code}].", ['dimension' => $dimension->code, 'value' => $code]);
        }
    }

    private function assertParentFits(DimensionValue $value): void
    {
        if ($value->parent_id === null) {
            return;
        }

        $parent = DimensionValue::query()->find($value->parent_id);

        $problem = match (true) {
            $parent === null, $parent->dimension_id !== $value->dimension_id => 'its parent is not in the same dimension',
            ! $parent->is_group => 'its parent is not a group',
            $value->exists && in_array($parent->id, $this->branch($value), true) => 'it cannot be placed below itself',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidDimension("[{$value->code}] cannot be placed there: {$problem}.", ['value' => $value->code]);
        }
    }

    private function isUsed(DimensionValue $value): bool
    {
        return LineDimension::query()->where('value_id', $value->id)->exists();
    }

    private function hasChildren(DimensionValue $value): bool
    {
        return DimensionValue::query()->where('parent_id', $value->id)->exists();
    }

    private function fresh(Dimension $dimension, DimensionValue|string $value): DimensionValue
    {
        $value = $this->value($dimension, $value);

        return DimensionValue::query()->lockForUpdate()->find($value->id)
            ?? throw new DimensionNotFound("Dimension value [{$value->code}] no longer exists.", ['value' => $value->code]);
    }
}
