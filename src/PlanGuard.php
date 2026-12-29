<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting;

use MohamedMoussaSoli\Accounting\Budgeting\Models\BudgetLine;
use MohamedMoussaSoli\Accounting\Closing\Models\Allocation;
use MohamedMoussaSoli\Accounting\Closing\Models\AllocationAccount;
use MohamedMoussaSoli\Accounting\Closing\Models\AllocationTarget;
use MohamedMoussaSoli\Accounting\Closing\Models\Deferral;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\DimensionInUse;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;

/**
 * Keeps the accounts and dimension values that budgets, deferrals, assets and
 * the like point to.
 */
final readonly class PlanGuard
{
    public function deletingAccount(Account $account): void
    {
        if (BudgetLine::query()->where('account_id', $account->id)->exists()
            || AllocationAccount::query()->where('account_id', $account->id)->exists()
            || Deferral::query()->where('account_id', $account->id)->orWhere('holding_account_id', $account->id)->exists()
            || $this->isUsed(Asset::class, ['account_id', 'depreciation_account_id', 'expense_account_id'], $account)
            || $this->isUsed(Loan::class, ['account_id', 'accrued_account_id', 'interest_account_id'], $account)) {
            throw new AccountInUse("Account [{$account->code}] is part of a budget, a deferral, an allocation, an asset or a loan.", ['account' => $account->code]);
        }
    }

    public function deletingValue(DimensionValue $value): void
    {
        if (BudgetLine::query()->where('value_id', $value->id)->exists()
            || AllocationTarget::query()->where('value_id', $value->id)->exists()
            || Allocation::query()->where('from_value_id', $value->id)->exists()) {
            throw new DimensionInUse("[{$value->code}] is part of a budget or an allocation.", ['value' => $value->code]);
        }
    }

    /**
     * @param  class-string<Asset|Loan>  $model
     * @param  non-empty-list<string>  $columns
     */
    private function isUsed(string $model, array $columns, Account $account): bool
    {
        return $model::query()->where('entity_id', $account->entity_id)->whereAny($columns, $account->id)->exists();
    }
}
