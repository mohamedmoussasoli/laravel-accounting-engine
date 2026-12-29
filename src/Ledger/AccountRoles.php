<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotPostable;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\AmbiguousAccountRole;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAccount;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountRole;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountRoleOverride;

/**
 * Names the purpose of an account, so code never mentions account numbers.
 */
final readonly class AccountRoles
{
    /** Takes the difference left by rounding converted amounts. */
    public const string FX_ROUNDING = 'fx_rounding';

    public const string EXCHANGE_GAIN = 'fx_gain_realized';

    public const string EXCHANGE_LOSS = 'fx_loss_realized';

    public const string UNREALIZED_GAIN = 'fx_gain_unrealized';

    public const string UNREALIZED_LOSS = 'fx_loss_unrealized';

    public const string RETAINED_EARNINGS = 'retained_earnings';

    public const string PREPAID_EXPENSES = 'prepaid_expenses';

    public const string DEFERRED_REVENUE = 'deferred_revenue';

    public const string ACCRUED_EXPENSES = 'accrued_expenses';

    public const string ACCRUED_REVENUE = 'accrued_revenue';

    public const string OPENING_BALANCES = 'opening_balances';

    public const string CASH_IN_TRANSIT = 'cash_in_transit';

    public const string FIXED_ASSETS = 'fixed_assets';

    public const string ACCUMULATED_DEPRECIATION = 'accumulated_depreciation';

    public const string DEPRECIATION_EXPENSE = 'depreciation_expense';

    public const string REVALUATION_SURPLUS = 'revaluation_surplus';

    public const string IMPAIRMENT_LOSS = 'impairment_loss';

    public const string ASSET_DISPOSAL_GAIN = 'asset_disposal_gain';

    public const string ASSET_DISPOSAL_LOSS = 'asset_disposal_loss';

    public const string LOANS_PAYABLE = 'loans_payable';

    public const string LOANS_RECEIVABLE = 'loans_receivable';

    public const string INTEREST_EXPENSE = 'interest_expense';

    public const string INTEREST_INCOME = 'interest_income';

    public const string INVESTMENTS = 'investments_in_subsidiaries';

    public const string GOODWILL = 'goodwill';

    public const string NON_CONTROLLING = 'non_controlling_interests';

    public const string TRANSLATION_RESERVE = 'translation_reserve';

    public function __construct(private Entity $entity, private ChartOfAccounts $accounts, private AuditLog $audit) {}

    public function assign(string $role, Account|string $account): void
    {
        if (preg_match('/^[a-z][a-z0-9_.]{0,99}$/D', $role) !== 1) {
            throw new InvalidAccount("[{$role}] is not a valid account role.", ['role' => $role]);
        }

        $account = $this->postable($account, $role);

        DB::transaction(function () use ($role, $account): void {
            $mapping = AccountRole::query()->updateOrCreate(
                ['entity_id' => $this->entity->id, 'role' => $role],
                ['account_id' => $account->id],
            );

            $this->audit->record($this->entity->id, 'account_role.assigned', $mapping, ['role' => $role, 'account' => $account->code]);
        });
    }

    /**
     * Uses another account whenever all the conditions hold, for example
     * ['category' => 'food', 'branch' => 'CAIRO'].
     *
     * @param  non-empty-array<string, string>  $when
     */
    public function override(string $role, Account|string $account, array $when): void
    {
        $this->resolve($role);
        $account = $this->postable($account, $role);
        $when = $this->normalize($when);

        DB::transaction(function () use ($role, $account, $when): void {
            $override = AccountRoleOverride::query()->updateOrCreate(
                ['entity_id' => $this->entity->id, 'role' => $role, 'conditions_key' => $this->key($when)],
                ['conditions' => $when, 'account_id' => $account->id],
            );

            $this->audit->record($this->entity->id, 'account_role.overridden', $override, ['role' => $role, 'account' => $account->code, 'when' => $when]);
        });
    }

    /**
     * @param  non-empty-array<string, string>  $when
     */
    public function removeOverride(string $role, array $when): void
    {
        $when = $this->normalize($when);

        DB::transaction(function () use ($role, $when): void {
            $override = AccountRoleOverride::query()
                ->where(['entity_id' => $this->entity->id, 'role' => $role, 'conditions_key' => $this->key($when)])
                ->first();

            if ($override !== null) {
                $override->delete();
                $this->audit->record($this->entity->id, 'account_role.override_removed', $override, ['role' => $role, 'when' => $when]);
            }
        });
    }

    /**
     * The override that matches the most conditions wins. Two that match
     * equally well are an error, not a guess.
     *
     * @param  array<string, string>  $context
     */
    public function resolve(string $role, array $context = []): Account
    {
        return $this->overridden($role, $context) ?? $this->mapped($role);
    }

    /**
     * For amounts that must be explained party by party.
     *
     * @param  array<string, string>  $context
     */
    public function resolveControl(string $role, array $context = []): Account
    {
        $account = $this->resolve($role, $context);

        return $account->is_control ? $account : throw new InvalidAccount(
            "The role [{$role}] leads to account [{$account->code}], which must be a control account so that open items are kept for it.",
            ['entity' => $this->entity->code, 'role' => $role, 'account' => $account->code],
        );
    }

    /**
     * Every account a role can lead to.
     *
     * @return list<int>
     */
    public function accounts(string $role): array
    {
        $overrides = AccountRoleOverride::query()->where('entity_id', $this->entity->id)->where('role', $role)->pluck('account_id');

        return array_values($overrides->push($this->mapped($role)->id)->unique()->all());
    }

    /**
     * @param  array<string, string>  $context
     */
    private function overridden(string $role, array $context): ?Account
    {
        if ($context === []) {
            return null;
        }

        $matches = AccountRoleOverride::query()
            ->with('account')
            ->where('entity_id', $this->entity->id)
            ->where('role', $role)
            ->orderBy('id')
            ->get()
            ->filter(fn (AccountRoleOverride $override): bool => array_diff_assoc($override->conditions, $context) === [])
            ->groupBy(fn (AccountRoleOverride $override): int => count($override->conditions))
            ->sortKeysDesc()
            ->first();

        if ($matches === null) {
            return null;
        }

        if ($matches->count() > 1) {
            throw new AmbiguousAccountRole(
                "Several accounts match the role [{$role}] equally well: {$matches->implode('account.code', ', ')}. Add an override that names all the conditions.",
                ['entity' => $this->entity->code, 'role' => $role],
            );
        }

        return $matches->first()?->account;
    }

    private function mapped(string $role): Account
    {
        return AccountRole::query()->with('account')->where('entity_id', $this->entity->id)->where('role', $role)->first()->account
            ?? throw new AccountRoleNotMapped(
                "Entity [{$this->entity->code}] has no account for the role [{$role}].",
                ['entity' => $this->entity->code, 'role' => $role],
            );
    }

    /**
     * @return array<string, string> account code by role
     */
    public function all(): array
    {
        return AccountRole::query()
            ->with('account')
            ->where('entity_id', $this->entity->id)
            ->orderBy('role')
            ->get()
            ->mapWithKeys(fn (AccountRole $mapping): array => [$mapping->role => $mapping->account->code])
            ->all();
    }

    private function postable(Account|string $account, string $role): Account
    {
        $account = $this->accounts->resolve($account);

        if ($account->is_group) {
            throw new AccountNotPostable("Group account [{$account->code}] cannot take a role.", ['account' => $account->code, 'role' => $role]);
        }

        return $account;
    }

    /**
     * @param  array<string, string>  $when
     * @return non-empty-array<string, string>
     */
    private function normalize(array $when): array
    {
        if ($when === []) {
            throw new InvalidAccount('An account override needs at least one condition.');
        }

        ksort($when);

        return $when;
    }

    /**
     * @param  array<string, string>  $when
     */
    private function key(array $when): string
    {
        return hash('sha256', json_encode($when, JSON_THROW_ON_ERROR));
    }
}
