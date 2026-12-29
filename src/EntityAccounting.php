<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting;

use DateTimeInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Approvals\Approvals;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetGuard;
use MohamedMoussaSoli\Accounting\Budgeting\Budgets;
use MohamedMoussaSoli\Accounting\Closing\Allocations;
use MohamedMoussaSoli\Accounting\Closing\Deferrals;
use MohamedMoussaSoli\Accounting\Closing\Holdings;
use MohamedMoussaSoli\Accounting\Closing\RecurringEntries;
use MohamedMoussaSoli\Accounting\Closing\RecurringTemplate;
use MohamedMoussaSoli\Accounting\Closing\Revaluation;
use MohamedMoussaSoli\Accounting\Closing\YearEnd;
use MohamedMoussaSoli\Accounting\Consolidation\Consolidation;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Contracts\Postable;
use MohamedMoussaSoli\Accounting\Core\Audit\AuditLog;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureManager;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureRegistry;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\CurrencyRepository;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRates;
use MohamedMoussaSoli\Accounting\Core\Rates\RateFinder;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Finance\Assets\Assets;
use MohamedMoussaSoli\Accounting\Finance\Banking\BankReconciliation;
use MohamedMoussaSoli\Accounting\Finance\Banking\BookLines;
use MohamedMoussaSoli\Accounting\Finance\BaseRates;
use MohamedMoussaSoli\Accounting\Finance\Cheques\Cheques;
use MohamedMoussaSoli\Accounting\Finance\CreditLimits;
use MohamedMoussaSoli\Accounting\Finance\Custody\Custodies;
use MohamedMoussaSoli\Accounting\Finance\DocumentCalculator;
use MohamedMoussaSoli\Accounting\Finance\Documents;
use MohamedMoussaSoli\Accounting\Finance\Liquidity\Liquidity;
use MohamedMoussaSoli\Accounting\Finance\Loans\Loans;
use MohamedMoussaSoli\Accounting\Finance\Numbering;
use MohamedMoussaSoli\Accounting\Finance\Once;
use MohamedMoussaSoli\Accounting\Finance\PaymentPlanner;
use MohamedMoussaSoli\Accounting\Finance\Payments;
use MohamedMoussaSoli\Accounting\Finance\Tax\Taxes;
use MohamedMoussaSoli\Accounting\Finance\Tax\TaxReport;
use MohamedMoussaSoli\Accounting\Finance\Tax\TaxReporter;
use MohamedMoussaSoli\Accounting\Finance\Treasury\MoneyAccounts;
use MohamedMoussaSoli\Accounting\Finance\Treasury\Transfers;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Activity;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Balance;
use MohamedMoussaSoli\Accounting\Ledger\Balances\Balances;
use MohamedMoussaSoli\Accounting\Ledger\Balances\BalanceUpdater;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerTotals;
use MohamedMoussaSoli\Accounting\Ledger\Balances\LedgerVerifier;
use MohamedMoussaSoli\Accounting\Ledger\ChartOfAccounts;
use MohamedMoussaSoli\Accounting\Ledger\Charts\ChartTemplates;
use MohamedMoussaSoli\Accounting\Ledger\Dimensions;
use MohamedMoussaSoli\Accounting\Ledger\Journals;
use MohamedMoussaSoli\Accounting\Ledger\Ledger;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Periods;
use MohamedMoussaSoli\Accounting\Ledger\Posting\EntryBalancer;
use MohamedMoussaSoli\Accounting\Ledger\Posting\EntryPreparer;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Ledger\Posting\LedgerWriter;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PostingHooks;
use MohamedMoussaSoli\Accounting\Linking\PostingRules;
use MohamedMoussaSoli\Accounting\Linking\Recorder;
use MohamedMoussaSoli\Accounting\Reporting\BalanceSheet;
use MohamedMoussaSoli\Accounting\Reporting\GeneralLedger;
use MohamedMoussaSoli\Accounting\Reporting\IncomeStatement;
use MohamedMoussaSoli\Accounting\Reporting\Reports;
use MohamedMoussaSoli\Accounting\Reporting\TrialBalance;
use MohamedMoussaSoli\Accounting\Subledger\OpenItemCheck;
use MohamedMoussaSoli\Accounting\Subledger\OpenItems;
use MohamedMoussaSoli\Accounting\Subledger\PartyReports;

/**
 * The accounting of one entity, and the entry point to everything about it.
 */
final readonly class EntityAccounting
{
    public function __construct(
        public Entity $entity,
        private AuditLog $audit,
        private ActorResolver $actors,
        private Sequences $sequences,
        private CurrencyRepository $currencies,
        private RateFinder $rateFinder,
        private FeatureRegistry $featureRegistry,
        private PostingHooks $hooks,
        private Container $container,
    ) {}

    /**
     * Starts a journal entry.
     */
    public function journal(?string $code = null): JournalBuilder
    {
        return new JournalBuilder($this->ledger(), $code ?? (string) config('accounting.entries.default_journal'));
    }

    /**
     * Starts the opening entry of a new set of books. What does not balance
     * goes to the opening_balances role, to be cleared by the accountant.
     */
    public function openingBalances(DateTimeInterface|string $date): JournalBuilder
    {
        return $this->journal()->on($date)->memo('Opening balances')->opening()->balanceWith(AccountRoles::OPENING_BALANCES);
    }

    public function ledger(): Ledger
    {
        $accounts = $this->accounts();
        $roles = $this->roles();
        $periods = $this->periods();
        $dimensions = $this->dimensions();
        $features = $this->features();

        return new Ledger(
            $this->entity,
            new EntryPreparer($this->entity, $accounts, $roles, $this->journals(), $this->rateFinder, $dimensions, $features),
            new LedgerWriter(
                $this->entity,
                $periods,
                new EntryBalancer($roles),
                new BalanceUpdater,
                $this->sequences,
                $this->currencies,
                $this->audit,
                $this->actors,
                $dimensions,
                $features,
                $this->hooks,
            ),
            $periods,
            $this->sequences,
        );
    }

    /**
     * An account by its code.
     */
    public function account(string $code): Account
    {
        return $this->accounts()->resolve($code);
    }

    public function accounts(): ChartOfAccounts
    {
        return new ChartOfAccounts($this->entity, $this->sequences, $this->audit);
    }

    /**
     * @param  string|list<array<string, mixed>>  $template  a template name, or its content
     */
    public function applyChart(string|array $template): void
    {
        (new ChartTemplates($this->accounts(), $this->roles()))->apply($template);
    }

    public function roles(): AccountRoles
    {
        return new AccountRoles($this->entity, $this->accounts(), $this->audit);
    }

    public function journals(): Journals
    {
        return new Journals($this->entity, $this->sequences, $this->audit);
    }

    public function periods(): Periods
    {
        return new Periods($this->entity, $this->sequences, $this->audit);
    }

    public function dimensions(): Dimensions
    {
        return new Dimensions($this->entity, $this->accounts(), $this->sequences, $this->audit);
    }

    public function rates(): ExchangeRates
    {
        return new ExchangeRates($this->entity, $this->rateFinder, $this->audit);
    }

    public function features(): FeatureManager
    {
        return new FeatureManager($this->entity, $this->featureRegistry, $this->audit);
    }

    /**
     * How the events of the host application become entries.
     */
    public function rules(): PostingRules
    {
        return new PostingRules($this->entity, $this->audit, $this->container);
    }

    /**
     * Posts an event of a document. Repeating it returns the same entry.
     */
    public function record(Model&Postable $document, string $event): JournalEntry
    {
        return $this->recorder()->record($document, $event);
    }

    /**
     * Replaces the entry of a document that was edited.
     */
    public function rerecord(Model&Postable $document, string $event, DateTimeInterface|string|null $reverseOn = null): JournalEntry
    {
        return $this->recorder()->rerecord($document, $event, $reverseOn);
    }

    /**
     * Reverses the entry of a document that was cancelled.
     */
    public function unrecord(Model $document, string $event, DateTimeInterface|string|null $on = null): ?JournalEntry
    {
        return $this->recorder()->unrecord($document, $event, $on);
    }

    public function recorder(): Recorder
    {
        return new Recorder($this->entity, $this->ledger(), $this->rules(), $this->sequences);
    }

    public function reverse(
        JournalEntry $entry,
        DateTimeInterface|string|null $on = null,
        ?string $memo = null,
        bool $allowSoftClosed = false,
    ): JournalEntry {
        return $this->ledger()->reverse($entry, $on, $memo, $allowSoftClosed);
    }

    /**
     * @param  Account|string  $account  an account or its code
     * @param  DateTimeInterface|string|null  $asOf  the last day included, or null for everything posted
     */
    public function balance(Account|string $account, DateTimeInterface|string|null $asOf = null, bool $includeAdjusting = true): Balance
    {
        $accounts = $this->accounts();

        return (new Balances($this->entity, $accounts, new LedgerTotals($this->entity)))->of(
            $accounts->resolve($account),
            $asOf === null ? null : LedgerDate::parse($asOf),
            $includeAdjusting,
        );
    }

    /**
     * What parties owe and are owed, and what settles what.
     */
    public function openItems(): OpenItems
    {
        return new OpenItems($this->entity, $this->ledger(), $this->periods(), $this->sequences, $this->audit, $this->actors);
    }

    /**
     * Invoices, bills and the notes that take them back.
     */
    public function documents(): Documents
    {
        $periods = $this->periods();

        return new Documents(
            $this->entity,
            $this->ledger(),
            $this->accounts(),
            $this->roles(),
            $periods,
            $this->openItems(),
            new DocumentCalculator($this->taxes()),
            $this->creditLimits(),
            $this->rateFinder,
            new Numbering($this->entity, $this->sequences, $periods),
            $this->sequences,
            $this->features(),
            $this->audit,
        );
    }

    /**
     * Aging and statements of customers and suppliers.
     */
    public function parties(): PartyReports
    {
        return new PartyReports($this->entity, $this->roles());
    }

    public function taxReport(DateTimeInterface|string $from, DateTimeInterface|string $to): TaxReport
    {
        return (new TaxReporter($this->entity))->between($from, $to);
    }

    public function taxes(): Taxes
    {
        return new Taxes($this->entity, $this->roles(), $this->sequences, $this->features(), $this->audit);
    }

    public function creditLimits(): CreditLimits
    {
        return new CreditLimits($this->entity, $this->roles(), $this->audit);
    }

    /**
     * Money from and to customers and suppliers.
     */
    public function payments(): Payments
    {
        $items = $this->openItems();
        $periods = $this->periods();

        return new Payments(
            $this->entity,
            $this->ledger(),
            $this->accounts(),
            $this->roles(),
            $periods,
            $items,
            new PaymentPlanner($this->entity, $items, $this->rateFinder),
            $this->rateFinder,
            new Numbering($this->entity, $this->sequences, $periods),
            $this->sequences,
            $this->features(),
            $this->audit,
        );
    }

    /**
     * Cash boxes and bank accounts.
     */
    public function moneyAccounts(): MoneyAccounts
    {
        return new MoneyAccounts($this->entity, $this->accounts(), $this->roles(), new LedgerTotals($this->entity), $this->sequences, $this->features(), $this->audit);
    }

    /**
     * Money between cash boxes and bank accounts.
     */
    public function transfers(): Transfers
    {
        $periods = $this->periods();

        return new Transfers(
            $this->entity,
            $this->ledger(),
            $this->moneyAccounts(),
            $periods,
            new BaseRates($this->entity, $this->rateFinder),
            new Numbering($this->entity, $this->sequences, $periods),
            new Once($this->entity, $this->sequences),
            $this->sequences,
            $this->features(),
            $this->audit,
        );
    }

    /**
     * Cheques from customers and to suppliers, until the bank pays them.
     */
    public function cheques(): Cheques
    {
        return new Cheques(
            $this->entity,
            $this->ledger(),
            $this->payments(),
            $this->moneyAccounts(),
            new BaseRates($this->entity, $this->rateFinder),
            $this->sequences,
            $this->features(),
            $this->audit,
            $this->actors,
        );
    }

    /**
     * Money that employees have to account for.
     */
    public function custodies(): Custodies
    {
        $periods = $this->periods();

        return new Custodies(
            $this->entity,
            $this->ledger(),
            $this->roles(),
            $this->moneyAccounts(),
            $periods,
            $this->openItems(),
            new BaseRates($this->entity, $this->rateFinder),
            new Numbering($this->entity, $this->sequences, $periods),
            new Once($this->entity, $this->sequences),
            $this->sequences,
            $this->features(),
            $this->audit,
        );
    }

    /**
     * Bank statements, and how they compare with the books.
     */
    public function bankReconciliation(): BankReconciliation
    {
        return new BankReconciliation($this->entity, $this->ledger(), $this->moneyAccounts(), new BookLines, $this->sequences, $this->features(), $this->audit, $this->actors);
    }

    /**
     * The money that is expected to come and go.
     */
    public function liquidity(): Liquidity
    {
        return new Liquidity($this->entity, $this->roles(), $this->moneyAccounts(), $this->loans(), new BaseRates($this->entity, $this->rateFinder));
    }

    /**
     * The statements of a group of companies, of which this one is the parent.
     */
    public function consolidation(): Consolidation
    {
        return new Consolidation($this->entity, $this->accounts(), $this->roles(), $this->rateFinder, $this->features(), $this->audit);
    }

    /**
     * Machines, buildings and the like, and their depreciation.
     */
    public function assets(): Assets
    {
        $periods = $this->periods();

        return new Assets(
            $this->entity,
            $this->ledger(),
            $this->accounts(),
            $this->roles(),
            $this->dimensions(),
            $periods,
            new BaseRates($this->entity, $this->rateFinder),
            new Numbering($this->entity, $this->sequences, $periods),
            new Once($this->entity, $this->sequences),
            $this->sequences,
            $this->features(),
            $this->audit,
        );
    }

    /**
     * Loans, their installments and their interest.
     */
    public function loans(): Loans
    {
        $periods = $this->periods();

        return new Loans(
            $this->entity,
            $this->ledger(),
            $this->accounts(),
            $this->roles(),
            $this->dimensions(),
            $this->moneyAccounts(),
            $periods,
            new BaseRates($this->entity, $this->rateFinder),
            new Numbering($this->entity, $this->sequences, $periods),
            new Once($this->entity, $this->sequences),
            $this->sequences,
            $this->features(),
            $this->audit,
        );
    }

    /**
     * Foreign balances at the rate of the last day of a period.
     */
    public function revaluation(): Revaluation
    {
        return new Revaluation(
            $this->entity,
            $this->ledger(),
            new Holdings($this->entity, new LedgerTotals($this->entity)),
            $this->roles(),
            $this->journals(),
            $this->dimensions(),
            $this->rateFinder,
            $this->features(),
        );
    }

    /**
     * Entries that come back, such as the rent.
     */
    public function recurring(): RecurringEntries
    {
        $template = new RecurringTemplate($this->ledger(), $this->accounts(), $this->roles(), $this->journals(), $this->dimensions(), $this->features());

        return new RecurringEntries($this->entity, $template, $this->sequences, $this->features(), $this->audit, $this->approvals(), $this->actors);
    }

    /**
     * Amounts that belong to several months.
     */
    public function deferrals(): Deferrals
    {
        return new Deferrals(
            $this->entity,
            $this->ledger(),
            $this->accounts(),
            $this->roles(),
            $this->dimensions(),
            $this->rateFinder,
            $this->approvals(),
            $this->sequences,
            $this->features(),
            $this->audit,
            $this->actors,
        );
    }

    /**
     * Shared costs, and the cost centers they go to.
     */
    public function allocations(): Allocations
    {
        return new Allocations(
            $this->entity,
            $this->ledger(),
            $this->accounts(),
            $this->dimensions(),
            new Activity($this->entity),
            $this->approvals(),
            $this->sequences,
            $this->features(),
            $this->audit,
            $this->actors,
        );
    }

    /**
     * Entries that somebody else has to look at before they are posted.
     */
    public function approvals(): Approvals
    {
        return new Approvals($this->entity, $this->ledger(), $this->journals(), $this->sequences, $this->features(), $this->audit, $this->actors);
    }

    /**
     * What is planned, compared with what happens.
     */
    public function budgets(): Budgets
    {
        return new Budgets($this->entity, $this->accounts(), $this->dimensions(), new Activity($this->entity), $this->sequences, $this->features(), $this->audit);
    }

    /**
     * @internal
     */
    public function budgetGuard(): BudgetGuard
    {
        return new BudgetGuard($this->entity, $this->accounts(), $this->dimensions(), new Activity($this->entity), $this->features(), $this->audit);
    }

    /**
     * Closes fiscal years, and reopens them.
     */
    public function yearEnd(): YearEnd
    {
        return new YearEnd(
            $this->entity,
            $this->ledger(),
            new Holdings($this->entity, new LedgerTotals($this->entity)),
            $this->roles(),
            $this->journals(),
            $this->periods(),
            $this->sequences,
            $this->audit,
        );
    }

    public function reports(): Reports
    {
        return new Reports($this->entity, $this->accounts(), new LedgerTotals($this->entity), $this->dimensions(), $this->roles());
    }

    /**
     * @param  array{string, string}|null  $dimension  a dimension code and a value code
     */
    public function incomeStatement(DateTimeInterface|string|null $from, DateTimeInterface|string $to, ?array $dimension = null): IncomeStatement
    {
        return $this->reports()->incomeStatement($from, $to, $dimension);
    }

    public function balanceSheet(DateTimeInterface|string $asOf): BalanceSheet
    {
        return $this->reports()->balanceSheet($asOf);
    }

    public function trialBalance(DateTimeInterface|string|null $from, DateTimeInterface|string $to): TrialBalance
    {
        return $this->reports()->trialBalance($from, $to);
    }

    public function generalLedger(Account|string $account, DateTimeInterface|string|null $from, DateTimeInterface|string $to): GeneralLedger
    {
        return $this->reports()->generalLedger($account, $from, $to);
    }

    public function verifier(): LedgerVerifier
    {
        return new LedgerVerifier($this->entity, $this->sequences, $this->audit, [new OpenItemCheck]);
    }
}
