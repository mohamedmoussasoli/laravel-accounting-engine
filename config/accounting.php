<?php

declare(strict_types=1);

use Brick\Math\RoundingMode;
use MohamedMoussaSoli\Accounting\Core\Audit\AuthActorResolver;
use MohamedMoussaSoli\Accounting\Core\Rates\DatabaseRateProvider;
use MohamedMoussaSoli\Accounting\Core\Support\SingleEntityResolver;

return [

    /*
     * Prefix of every table the package owns. Choose it before the first migration.
     */
    'table_prefix' => 'acc_',

    /*
     * Set to false after publishing the migrations, for example to move them
     * into a tenant migrations folder.
     */
    'run_migrations' => true,

    /*
     * Used when converting between currencies.
     */
    'rounding' => RoundingMode::HalfUp,

    /*
     * Extra currencies, or overrides of the ISO 4217 minor units: ['PTS' => 0].
     * The minor units of a currency are locked after its first use.
     */
    'currencies' => [],

    'rates' => [
        'provider' => DatabaseRateProvider::class,
        'default_type' => 'spot',

        /*
         * How many days old a rate may be when the exact day has none.
         * null means any age.
         */
        'max_age_days' => 7,

        /*
         * Currency used to derive a cross rate when no direct rate exists.
         */
        'pivot' => null,
    ],

    'entries' => [
        'default_journal' => 'GEN',

        /*
         * Tokens: {journal}, {year}, {number}. Leaving out {journal} or {year}
         * makes the sequence run across journals or years.
         */
        'number_format' => '{journal}-{year}-{number}',
        'number_padding' => 6,
    ],

    /*
     * Default state of optional features. Every entity can override it. What is
     * off refuses new operations and keeps its data.
     */
    'features' => [
        'dimensions' => true,
        'approvals' => false,
        'deferrals' => true,
        'allocations' => false,
        'budgets' => true,
        'fx_revaluation' => true,
        'recurring' => true,
        'receivables' => true,
        'payables' => true,
        'payments' => true,
        'taxes' => true,
        'treasury' => true,
        'cheques' => true,
        'bank_reconciliation' => true,
        'expenses' => true,
        'fixed_assets' => true,
        'loans' => false,
        'consolidation' => false,
    ],

    /*
     * Classes that implement Contracts\PostingHook. They run in the transaction
     * of every entry and can cancel it.
     */
    'posting_hooks' => [],

    /*
     * How the events of your documents become entries, by event name: a table of
     * account roles and amount names, or a class that implements PostingRule.
     * An entity can replace a table with its own. There are ready-made rules
     * for inventory, factories and payroll, see PostingRules::apply().
     *
     * 'sales.invoice.issued' => [
     *     'journal' => 'GEN',
     *     'debit' => ['accounts_receivable' => 'gross'],
     *     'credit' => ['sales_revenue' => 'net', 'vat_output' => 'tax'],
     * ],
     */
    'rules' => [],

    'closing' => [
        /*
         * Codes of the journals the closing of a period or a year posts to.
         */
        'journals' => [
            'revaluation' => 'GEN',
            'year_end' => 'GEN',
            'deferrals' => 'GEN',
            'allocations' => 'GEN',
        ],

        /*
         * Which stored rates value foreign balances. null means the default
         * type, 'closing' the rates you entered with that type.
         */
        'rate_type' => null,
    ],

    'finance' => [
        /*
         * Codes of the journals the finance modules post to.
         */
        'journals' => [
            'settlements' => 'GEN',
            'payments' => 'GEN',
            'documents' => 'GEN',
            'treasury' => 'GEN',
            'assets' => 'GEN',
            'loans' => 'GEN',
        ],

        /*
         * Numbers of payments, documents and the like. {year} is the fiscal year; every
         * kind counts on its own.
         */
        'numbers' => [
            'receipt' => 'RCT-{year}-{number}',
            'payment' => 'PMT-{year}-{number}',
            'customer_refund' => 'CRF-{year}-{number}',
            'supplier_refund' => 'SRF-{year}-{number}',
            'invoice' => 'INV-{year}-{number}',
            'credit_note' => 'CN-{year}-{number}',
            'bill' => 'BILL-{year}-{number}',
            'debit_note' => 'DN-{year}-{number}',
            'transfer' => 'TRF-{year}-{number}',
            'custody' => 'CST-{year}-{number}',
            'custody_settlement' => 'CSS-{year}-{number}',
            'asset' => 'FA-{number}',
            'loan' => 'LN-{number}',
        ],

        'reconciliation' => [
            /*
             * How many days apart the bank and the books may have the same
             * money when it is matched automatically.
             */
            'days' => 5,
        ],

        'taxes' => [
            /*
             * 'line' rounds the taxes of every line. 'document' rounds the
             * total of each tax, which is what some authorities check.
             */
            'rounding' => 'line',
        ],
    ],

    'consolidation' => [
        /*
         * Which stored rates translate the books of a company that keeps them
         * in another currency: those of the last day, and the average of each
         * month, stored for the last day of that month. null is the default type.
         */
        'closing_rate' => null,
        'average_rate' => 'average',

        /*
         * Roles that hold what group companies have with each other: first the
         * one with a debit balance. Only what both sides agree on is taken out;
         * the rest stays visible.
         */
        'intercompany' => [
            ['intercompany_receivable', 'intercompany_payable'],
            ['intercompany_expenses', 'intercompany_revenue'],
        ],
    ],

    'reports' => [
        /*
         * The headings of the income statement. An account code stands for
         * everything below it; a heading without accounts is a subtotal. These
         * fit the bundled charts. Accounts that no heading names are listed
         * under "other revenue" and "other expenses", never left out.
         */
        'income_statement' => [
            ['key' => 'sales', 'name' => ['en' => 'Net sales', 'ar' => 'صافي المبيعات'], 'accounts' => ['4101', '4102', '4103', '4190', '4191']],
            ['key' => 'cost_of_sales', 'name' => ['en' => 'Cost of sales', 'ar' => 'تكلفة المبيعات'], 'accounts' => ['5100']],
            ['key' => 'gross_profit', 'name' => ['en' => 'Gross profit', 'ar' => 'مجمل الربح']],
            ['key' => 'operating_expenses', 'name' => ['en' => 'Operating expenses', 'ar' => 'المصروفات التشغيلية'], 'accounts' => ['5200']],
            ['key' => 'operating_profit', 'name' => ['en' => 'Operating profit', 'ar' => 'ربح التشغيل']],
            ['key' => 'other_income', 'name' => ['en' => 'Other income', 'ar' => 'إيرادات أخرى'], 'accounts' => ['4201', '4202', '4210', '4220', '4301', '4302']],
            ['key' => 'finance_costs', 'name' => ['en' => 'Finance costs', 'ar' => 'المصروفات التمويلية'], 'accounts' => ['5300']],
            ['key' => 'profit_before_tax', 'name' => ['en' => 'Profit before tax', 'ar' => 'الربح قبل الضريبة']],
            ['key' => 'income_tax', 'name' => ['en' => 'Income tax', 'ar' => 'ضريبة الدخل'], 'accounts' => ['5400']],
        ],

        /*
         * Where the accounts of the balance sheet belong in the cash flow
         * statement. A code stands for everything below it, unless something
         * below it is named too. What nothing names is operating.
         */
        'cash_flow' => [
            'cash' => ['1100'],
            'investing' => ['1240', '1500', '1700', '1801', '3501'],
            'financing' => ['2300', '3000'],

            /*
             * Revenue and expenses that are not operating, and where they
             * belong instead.
             */
            'not_operating' => [
                'investing' => ['4202', '5260', '5290', '5291'],
                'financing' => [],
            ],

            /*
             * Where depreciation adds up. Whatever is posted together with it
             * is recognised, also when a factory has it among its overhead.
             */
            'depreciation' => ['1590'],
        ],
    ],

    /*
     * Tells Accounting::current() which company is in use. The default works
     * for applications with one company.
     */
    'entity_resolver' => SingleEntityResolver::class,

    /*
     * Resolves who performed an operation, for the audit trail.
     */
    'actor_resolver' => AuthActorResolver::class,

];
