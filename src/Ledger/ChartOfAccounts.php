<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAccount;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

/**
 * The account tree of one entity.
 */
final readonly class ChartOfAccounts
{
    private const array EDITABLE = [
        'code', 'name', 'type', 'normal_side', 'parent_id', 'currency', 'is_group', 'is_control', 'is_monetary', 'is_active',
    ];

    public function __construct(private Entity $entity, private Sequences $sequences, private AuditLog $audit) {}

    /**
     * @param  array<string, string>|string  $name  one name per locale, or the name in the current locale
     * @param  Side|null  $normalSide  set it for contra accounts such as accumulated depreciation
     */
    public function create(
        string $code,
        array|string $name,
        AccountType $type,
        Account|string|null $parent = null,
        ?Side $normalSide = null,
        ?string $currency = null,
        bool $group = false,
        bool $control = false,
        bool $monetary = false,
    ): Account {
        return DB::transaction(function () use ($code, $name, $type, $parent, $normalSide, $currency, $group, $control, $monetary): Account {
            $this->sequences->lockLedger($this->entity);

            if ($this->find($code) !== null) {
                throw new InvalidAccount("Account code [{$code}] is already used.", ['account' => $code]);
            }

            $account = Account::query()->create([
                'entity_id' => $this->entity->id,
                'parent_id' => $parent === null ? null : $this->resolve($parent)->id,
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'normal_side' => $normalSide ?? $type->normalSide(),
                'currency' => $currency,
                'is_group' => $group,
                'is_control' => $control,
                'is_monetary' => $monetary,
            ]);

            $this->audit->record($this->entity->id, 'account.created', $account, ['code' => $code, 'type' => $type->value]);

            return $account;
        });
    }

    /**
     * @param  array<string, mixed>  $changes  columns of the account
     */
    public function update(Account|string $account, array $changes): Account
    {
        $unknown = array_diff(array_keys($changes), self::EDITABLE);

        if ($unknown !== []) {
            throw new InvalidAccount('These account attributes cannot be edited: '.implode(', ', $unknown).'.');
        }

        return DB::transaction(function () use ($account, $changes): Account {
            $this->sequences->lockLedger($this->entity);

            $account = $this->fresh($account)->fill($changes);

            if ($account->isDirty('code') && $this->find($account->code) !== null) {
                throw new InvalidAccount("Account code [{$account->code}] is already used.", ['account' => $account->code]);
            }

            $account->save();

            if ($account->wasChanged()) {
                $this->audit->record($this->entity->id, 'account.updated', $account, ['changes' => $changes]);
            }

            return $account;
        });
    }

    public function delete(Account|string $account): void
    {
        DB::transaction(function () use ($account): void {
            $this->sequences->lockLedger($this->entity);

            $account = $this->fresh($account);
            $account->delete();

            $this->audit->record($this->entity->id, 'account.deleted', $account, ['code' => $account->code]);
        });
    }

    public function find(string $code): ?Account
    {
        return Account::query()->where('entity_id', $this->entity->id)->where('code', $code)->first();
    }

    /**
     * Accepts an account of this entity, or its code.
     */
    public function resolve(Account|string $account): Account
    {
        if (is_string($account)) {
            return $this->find($account) ?? throw new AccountNotFound(
                "Entity [{$this->entity->code}] has no account [{$account}].",
                ['entity' => $this->entity->code, 'account' => $account],
            );
        }

        if ($account->entity_id !== $this->entity->id) {
            throw new EntityMismatch(
                "Account [{$account->code}] does not belong to entity [{$this->entity->code}].",
                ['entity' => $this->entity->code, 'account' => $account->code],
            );
        }

        return $account;
    }

    /**
     * Every account in tree order, each followed by its descendants.
     *
     * @return list<array{account: Account, level: int}>
     */
    public function tree(): array
    {
        $byParent = Account::query()
            ->where('entity_id', $this->entity->id)
            ->orderBy('code')
            ->get()
            ->groupBy(fn (Account $account): int => $account->parent_id ?? 0);

        $walk = function (int $parentId, int $level) use (&$walk, $byParent): array {
            $rows = [];

            foreach ($byParent->get($parentId, []) as $account) {
                $rows[] = ['account' => $account, 'level' => $level];
                array_push($rows, ...$walk($account->id, $level + 1));
            }

            return $rows;
        };

        return $walk(0, 0);
    }

    /**
     * The ids of an account and everything below it.
     *
     * @return non-empty-list<int>
     */
    public function branch(Account $account): array
    {
        $ids = [$account->id];
        $parents = $ids;

        while ($parents !== []) {
            /** @var list<int> $parents */
            $parents = Account::query()->whereIn('parent_id', $parents)->pluck('id')->all();
            array_push($ids, ...$parents);
        }

        return $ids;
    }

    /**
     * Fails when the account was deleted since it was loaded.
     */
    private function fresh(Account|string $account): Account
    {
        $account = $this->resolve($account);

        return Account::query()->lockForUpdate()->find($account->id)
            ?? throw new AccountNotFound("Account [{$account->code}] no longer exists.", ['account' => $account->code]);
    }
}
