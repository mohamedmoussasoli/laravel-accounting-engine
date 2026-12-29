<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger;

use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAccount;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAccountHierarchy;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountRoleOverride;

/**
 * Keeps the chart of accounts consistent, whichever code path saves an account.
 */
final class AccountGuard
{
    /** Changing any of these would reinterpret lines that already exist. */
    private const array LOCKED_BY_LINES = ['entity_id', 'type', 'normal_side', 'currency', 'is_group', 'is_control'];

    public function saving(Account $account): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$/D', $account->code) !== 1) {
            throw new InvalidAccount("[{$account->code}] is not a valid account code.", ['account' => $account->code]);
        }

        if ($account->currency !== null) {
            $account->currency = Currency::of($account->currency)->code;
        }

        if ($account->is_group && $account->is_control) {
            throw new InvalidAccount("Account [{$account->code}] cannot be both a group and a control account.", ['account' => $account->code]);
        }

        if ($account->exists) {
            $this->assertChangeIsSafe($account);
        }

        if ($account->parent_id !== null) {
            $this->assertParentFits($account);
        }
    }

    public function deleting(Account $account): void
    {
        $reason = match (true) {
            $account->lines()->exists() => 'it has journal lines',
            $account->children()->exists() => 'it has child accounts',
            $account->roles()->exists(),
            AccountRoleOverride::query()->where('account_id', $account->id)->exists() => 'an account role points to it',
            default => null,
        };

        if ($reason !== null) {
            throw new AccountInUse("Account [{$account->code}] cannot be deleted: {$reason}.", ['account' => $account->code]);
        }
    }

    private function assertChangeIsSafe(Account $account): void
    {
        if ($account->isDirty(self::LOCKED_BY_LINES) && $account->lines()->exists()) {
            throw new AccountInUse(
                "Account [{$account->code}] has journal lines, so its type, side, currency, level and control setting cannot change.",
                ['account' => $account->code],
            );
        }

        if ($account->isDirty(['entity_id', 'type', 'is_group']) && $account->children()->exists()) {
            throw new InvalidAccountHierarchy(
                "Account [{$account->code}] has child accounts that depend on its type and level.",
                ['account' => $account->code],
            );
        }
    }

    private function assertParentFits(Account $account): void
    {
        $parent = Account::query()->find($account->parent_id);

        $problem = match (true) {
            $parent === null => 'its parent does not exist',
            $parent->entity_id !== $account->entity_id => 'its parent belongs to another entity',
            ! $parent->is_group => 'its parent is not a group account',
            $parent->type !== $account->type => 'its parent has another type',
            $this->isWithin($parent, $account) => 'it cannot be placed below itself',
            default => null,
        };

        if ($problem !== null) {
            throw new InvalidAccountHierarchy("Account [{$account->code}] cannot be placed there: {$problem}.", ['account' => $account->code]);
        }
    }

    private function isWithin(Account $candidate, Account $ancestor): bool
    {
        for ($node = $candidate; $node !== null; $node = $node->parent) {
            if ($ancestor->exists && $node->is($ancestor)) {
                return true;
            }
        }

        return false;
    }
}
