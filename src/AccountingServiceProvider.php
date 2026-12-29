<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use MohamedMoussaSoli\Accounting\Approvals\Models\ApprovalRule;
use MohamedMoussaSoli\Accounting\Approvals\Models\Approver;
use MohamedMoussaSoli\Accounting\Approvals\RequireApproval;
use MohamedMoussaSoli\Accounting\Budgeting\EnforceBudgets;
use MohamedMoussaSoli\Accounting\Budgeting\Models\Budget;
use MohamedMoussaSoli\Accounting\Budgeting\Models\BudgetLine;
use MohamedMoussaSoli\Accounting\Closing\Models\Allocation;
use MohamedMoussaSoli\Accounting\Closing\Models\AllocationAccount;
use MohamedMoussaSoli\Accounting\Closing\Models\AllocationTarget;
use MohamedMoussaSoli\Accounting\Closing\Models\Deferral;
use MohamedMoussaSoli\Accounting\Closing\Models\DeferralPart;
use MohamedMoussaSoli\Accounting\Closing\Models\RecurringEntry;
use MohamedMoussaSoli\Accounting\Console\InstallCommand;
use MohamedMoussaSoli\Accounting\Console\ProtectCommand;
use MohamedMoussaSoli\Accounting\Console\RecurringCommand;
use MohamedMoussaSoli\Accounting\Console\VerifyCommand;
use MohamedMoussaSoli\Accounting\Consolidation\Models\GroupMember;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Contracts\EntityResolver;
use MohamedMoussaSoli\Accounting\Contracts\ExchangeRateProvider;
use MohamedMoussaSoli\Accounting\Core\Features\Feature;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureRegistry;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Models\CurrencyRecord;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Models\ExchangeRateRecord;
use MohamedMoussaSoli\Accounting\Core\Models\FeatureSetting;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Core\Models\NumberSequence;
use MohamedMoussaSoli\Accounting\Core\Money\CurrencyRepository;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;
use MohamedMoussaSoli\Accounting\Finance\Models\AssetMovement;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatementLine;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\ChequeEvent;
use MohamedMoussaSoli\Accounting\Finance\Models\CreditLimit;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\CustodySettlement;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Finance\Models\DocumentLine;
use MohamedMoussaSoli\Accounting\Finance\Models\DocumentTax;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Finance\Models\LoanInstallment;
use MohamedMoussaSoli\Accounting\Finance\Models\LoanMovement;
use MohamedMoussaSoli\Accounting\Finance\Models\MoneyAccount;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Finance\Models\ReconciledLine;
use MohamedMoussaSoli\Accounting\Finance\Models\Reconciliation;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;
use MohamedMoussaSoli\Accounting\Finance\Models\TaxRate;
use MohamedMoussaSoli\Accounting\Finance\Models\Transfer;
use MohamedMoussaSoli\Accounting\Finance\Treasury\GuardMoneyAccounts;
use MohamedMoussaSoli\Accounting\Ledger\EntityGuard;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountBalance;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountRole;
use MohamedMoussaSoli\Accounting\Ledger\Models\AccountRoleOverride;
use MohamedMoussaSoli\Accounting\Ledger\Models\Dimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\Journal;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Models\LineDimension;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PostingHooks;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\Models\Settlement;
use MohamedMoussaSoli\Accounting\Subledger\RegisterOpenItems;

final class AccountingServiceProvider extends ServiceProvider
{
    private const array MODELS = [
        AuditEvent::class,
        CurrencyRecord::class,
        Entity::class,
        ExchangeRateRecord::class,
        FeatureSetting::class,
        NumberSequence::class,
        ApprovalRule::class,
        Approver::class,
        Budget::class,
        BudgetLine::class,
        Allocation::class,
        AllocationAccount::class,
        AllocationTarget::class,
        Deferral::class,
        DeferralPart::class,
        RecurringEntry::class,
        GroupMember::class,
        Asset::class,
        AssetMovement::class,
        BankStatement::class,
        BankStatementLine::class,
        Cheque::class,
        ChequeEvent::class,
        CreditLimit::class,
        Custody::class,
        CustodySettlement::class,
        Document::class,
        DocumentLine::class,
        DocumentTax::class,
        Loan::class,
        LoanInstallment::class,
        LoanMovement::class,
        MoneyAccount::class,
        Payment::class,
        ReconciledLine::class,
        Reconciliation::class,
        Tax::class,
        TaxRate::class,
        Transfer::class,
        Account::class,
        AccountBalance::class,
        AccountDimension::class,
        AccountRole::class,
        AccountRoleOverride::class,
        Dimension::class,
        DimensionValue::class,
        FiscalYear::class,
        Journal::class,
        JournalEntry::class,
        JournalLine::class,
        LineDimension::class,
        Period::class,
        OpenItem::class,
        Settlement::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/accounting.php', 'accounting');

        $this->app->singleton(CurrencyRepository::class, fn (): CurrencyRepository => new CurrencyRepository(config('accounting.currencies')));
        $this->app->singleton(FeatureRegistry::class, function (): FeatureRegistry {
            $registry = new FeatureRegistry;
            $registry->register(new Feature('dimensions', enabledByDefault: true));
            $registry->register(new Feature('approvals', blocker: fn (Entity $entity): ?string => JournalEntry::query()->where('status', EntryStatus::Pending)->where('entity_id', $entity->id)->exists()
                ? 'entries are still waiting for approval.' : null));
            $registry->register(new Feature('deferrals', enabledByDefault: true));
            $registry->register(new Feature('allocations', requires: ['dimensions']));
            $registry->register(new Feature('budgets', enabledByDefault: true));
            $registry->register(new Feature('fx_revaluation', enabledByDefault: true));
            $registry->register(new Feature('recurring', enabledByDefault: true));
            $registry->register(new Feature('receivables', enabledByDefault: true));
            $registry->register(new Feature('payables', enabledByDefault: true));
            $registry->register(new Feature('payments', requires: [['receivables', 'payables']], enabledByDefault: true));
            $registry->register(new Feature('taxes', enabledByDefault: true));
            $registry->register(new Feature('treasury', enabledByDefault: true, blocker: fn (Entity $entity): ?string => Transfer::query()->inTransit()->where('entity_id', $entity->id)->exists()
                ? 'transfers are still on their way.' : null));
            $registry->register(new Feature('cheques', requires: ['treasury'], enabledByDefault: true, blocker: fn (Entity $entity): ?string => Cheque::query()->open()->where('entity_id', $entity->id)->exists()
                ? 'cheques are still waiting to be paid.' : null));
            $registry->register(new Feature('bank_reconciliation', requires: ['treasury'], enabledByDefault: true, blocker: fn (Entity $entity): ?string => BankStatement::query()->incomplete()->where('entity_id', $entity->id)->exists()
                ? 'a statement is not reconciled yet.' : null));
            $registry->register(new Feature('expenses', requires: ['treasury'], enabledByDefault: true, blocker: fn (Entity $entity): ?string => Custody::query()->outstanding()->where('entity_id', $entity->id)->exists()
                ? 'employees still hold money to account for.' : null));
            $registry->register(new Feature('fixed_assets', enabledByDefault: true));
            $registry->register(new Feature('loans', requires: ['treasury'], blocker: fn (Entity $entity): ?string => Loan::query()->unsettled()->where('entity_id', $entity->id)->exists()
                ? 'loans are not paid back yet.' : null));
            $registry->register(new Feature('consolidation'));

            return $registry;
        });
        $this->app->singleton(PostingHooks::class, function (Application $app): PostingHooks {
            $hooks = new PostingHooks($app);
            $hooks->register(RequireApproval::class);
            $hooks->register(RegisterOpenItems::class);
            $hooks->register(GuardMoneyAccounts::class);
            $hooks->register(EnforceBudgets::class);

            foreach (config('accounting.posting_hooks') as $hook) {
                $hooks->register($hook);
            }

            return $hooks;
        });
        $this->app->bind(ActorResolver::class, fn (Application $app) => $app->make(config('accounting.actor_resolver')));
        $this->app->bind(EntityResolver::class, fn (Application $app) => $app->make(config('accounting.entity_resolver')));
        $this->app->bind(ExchangeRateProvider::class, fn (Application $app) => $app->make(config('accounting.rates.provider')));
    }

    public function boot(): void
    {
        Relation::morphMap(array_combine(array_map(Model::morphAlias(...), self::MODELS), self::MODELS));

        Entity::updating(fn (Entity $entity) => app(EntityGuard::class)->updating($entity));
        Account::updating(fn (Account $account) => app(GuardMoneyAccounts::class)->updating($account));
        Account::deleting(fn (Account $account) => app(GuardMoneyAccounts::class)->deleting($account));
        Account::deleting(fn (Account $account) => app(PlanGuard::class)->deletingAccount($account));
        DimensionValue::deleting(fn (DimensionValue $value) => app(PlanGuard::class)->deletingValue($value));

        if (config('accounting.run_migrations')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/accounting.php' => config_path('accounting.php')], 'accounting-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'accounting-migrations');
            $this->commands([InstallCommand::class, ProtectCommand::class, RecurringCommand::class, VerifyCommand::class]);
        }
    }
}
