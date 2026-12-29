# Laravel Accounting Engine

Double-entry accounting and finance for any Laravel application, in many currencies. Your application keeps its own models and screens. It tells the package what happened, and the package keeps the books.

This guide covers installing the package and linking it to your application. The [full documentation](https://mohamedmoussasoli.github.io/laravel-accounting-engine/) covers every feature, method and error. It is also in the `docs` folder. The package has not reached version 1.0, so method names can still change.

> Have an accountant review the chart of accounts, the tax rates and the posting rules before you use them for real books.

- [Requirements](#requirements)
- [Install](#install)
- [The first entry](#the-first-entry)
- [Five things to know](#five-things-to-know)
- [Link your application](#link-your-application)
- [More than one company](#more-than-one-company)
- [Foreign currencies](#foreign-currencies)
- [Go live](#go-live)
- [Turn features on and off](#turn-features-on-and-off)
- [Extend it](#extend-it)
- [When something is refused](#when-something-is-refused)
- [Update the package](#update-the-package)
- [License](#license)

## Requirements

- PHP 8.3 or later
- Laravel 12 or 13
- MySQL, PostgreSQL or SQLite

If several processes write to one SQLite file, set `'transaction_mode' => 'IMMEDIATE'` on its connection. Otherwise two writers at the same moment can get "database is locked". Laravel uses this setting from PHP 8.4 on.

## Install

The package is not on Packagist yet, so tell Composer where it is:

```bash
composer config repositories.accounting vcs https://github.com/mohamedmoussasoli/laravel-accounting-engine.git
```

```bash
composer require mohamedmoussasoli/laravel-accounting-engine:dev-main
```

Publish the config:

```bash
php artisan vendor:publish --tag=accounting-config
```

Look at `table_prefix` in `config/accounting.php` now. Every table starts with it (`acc_` by default), and it cannot change after the first migration.

Then create the tables and your first company:

```bash
php artisan accounting:install --entity=ACME --name="Acme Trading" --currency=EGP --fiscal-start=2027-01-01 --chart=general
```

| Option | Meaning |
|---|---|
| `--entity` | A short code for the company |
| `--currency` | The currency its books are kept in. It is locked after the first entry |
| `--fiscal-start` | The first day of its fiscal year. The year gets twelve monthly periods, all open |
| `--chart` | `general`, `egypt`, or `none` to build your own chart of accounts |
| `--skip-migrations` | Leaves the migrations to you |

Without options, the command asks for them. It is safe to run again: a company that exists is left alone.

## The first entry

```php
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Facades\Accounting;

$books = Accounting::current();

$books->journal()
    ->on('2027-01-01')
    ->memo('Capital paid in')
    ->debit('main_bank', Money::of('50000', 'EGP'))
    ->credit('capital', Money::of('50000', 'EGP'))
    ->post();

$books->balance('1110')->base->amount(); // "50000.00"
$books->trialBalance(null, '2027-01-31')->toArray();
```

## Five things to know

1. **Company.** `Accounting::current()` returns the books of the company in use, and `Accounting::for('ACME')` those of a named one. Everything starts from there.
2. **Account roles.** Code names a role such as `main_bank`, never an account number. The chart says which account has the role, so an accountant can change it without a code change. In `debit()` and `credit()` a string is always a role; for a specific account, pass `$books->account('1110')`. All roles are in `resources/charts/general.php`.
3. **Control accounts.** Accounts such as receivables and payables need a customer or supplier (a *party*) on every line, and manual entries cannot touch them. Entries that come from your documents can.
4. **Money.** Pass amounts as strings or integers, or as `Money`. Floats are refused, because they lose cents.
5. **Posted entries never change.** To correct one, reverse it. The package does this for you when a document is edited or cancelled.

## Link your application

There are two ways to link, and one application can use both. For a single document use only one of them, or it is counted twice.

| | Use it when |
|---|---|
| **Your own documents** (steps 1 to 5) | You already have invoices, orders or payrolls with their own tables and screens |
| **Documents of the package** ([below](#use-the-documents-of-the-package)) | You have none yet, and want numbering, taxes, discounts and credit limits done for you |

### 1. Say what a document is worth

Implement `Postable` on your model. `toPosting()` returns the date, the party and the amounts, each with a name you choose. It does not mention accounts.

```php
// app/Models/Invoice.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MohamedMoussaSoli\Accounting\Contracts\Postable;
use MohamedMoussaSoli\Accounting\Linking\HasAccountingEntries;
use MohamedMoussaSoli\Accounting\Linking\PostingData;

class Invoice extends Model implements Postable
{
    use HasAccountingEntries;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'due_on' => 'date', 'net' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function toPosting(string $event): PostingData
    {
        return PostingData::make()
            ->on($this->issued_on)
            ->dueOn($this->due_on)
            ->currency($this->currency)
            ->party($this->customer)
            ->reference($this->number)
            ->amount('net', $this->net)
            ->amount('tax', $this->tax)
            ->amount('gross', $this->total);
    }
}
```

Call `currency()` before `amount()`. An amount of zero adds no line, but every amount the rule names must be given.

One document can have several events, such as `invoice.issued` and `invoice.written_off`. Use `$event` to return different amounts for each.

A customer or supplier can be any saved model. To show its name in statements, implement `AccountingParty`:

```php
// app/Models/Customer.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Contracts\AccountingParty;

class Customer extends Model implements AccountingParty
{
    protected $guarded = [];

    public function accountingName(): string
    {
        return $this->name;
    }
}
```

### 2. Say where the amounts go

Add a rule for each event to `config/accounting.php`. It maps account roles to the amount names from step 1:

```php
// config/accounting.php
'rules' => [
    'invoice.issued' => [
        'debit' => ['accounts_receivable' => 'gross'],
        'credit' => ['sales_revenue' => 'net', 'vat_output' => 'tax'],
    ],
],
```

A role can take several amounts: `'sales_revenue' => ['net', 'shipping']`.

To give one company its own rule, store it instead. It replaces the one in the config:

```php
$books->rules()->define('invoice.issued', [
    'debit' => ['accounts_receivable' => 'gross'],
    'credit' => ['service_revenue' => 'net', 'vat_output' => 'tax'],
]);
```

`$books->rules()->forget('invoice.issued')` goes back to the config.

There are ready-made rules for three areas. Your application works out the cost or the salary; the rule posts it:

```php
$books->rules()->apply('inventory'); // or 'factory', or 'payroll'
```

The events and the amounts they need are in `resources/rules`.

### 3. Record what happens

Record the event in the same transaction as your own change, so that both are saved or neither is:

```php
// app/Actions/IssueInvoice.php
namespace App\Actions;

use App\Models\Invoice;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Facades\Accounting;

class IssueInvoice
{
    public function __invoke(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice): void {
            $invoice->update(['status' => 'issued']);

            Accounting::current()->record($invoice, 'invoice.issued');
        });
    }
}
```

| When | Call | What it does |
|---|---|---|
| It happened | `record($invoice, 'invoice.issued')` | Posts the entry. Calling it again returns the same entry, so retries and queued jobs are safe |
| It was edited | `rerecord($invoice, 'invoice.issued')` | Reverses the old entry and posts the new amounts. Does nothing when nothing changed |
| It was cancelled | `unrecord($invoice, 'invoice.issued')` | Reverses the entry |

If you delete a document, call `unrecord()` first. Deleting your model does not touch the books.

An invoice that was already paid cannot be edited or cancelled until its payment is undone.

### 4. Record payments

A document that posts to receivables or payables stays open until it is paid. Pay it by passing your own model to `against()`:

```php
$payment = $books->payments()
    ->receive($invoice->customer, Money::of('114', 'EGP'))
    ->on('2027-01-20')
    ->through('main_bank')
    ->against($invoice)
    ->post();
```

- `pay($supplier, ...)` pays a supplier.
- `against($invoice, Money::of('50', 'EGP'))` pays a part.
- `settleOldest()` instead of `against()` pays the oldest documents first.
- `$books->payments()->void($payment)` undoes the payment and opens the invoice again.

### 5. Show the result

```php
$invoice->accountingEntries;                                   // every entry the invoice caused

$books->parties()->statement($customer, null, '2027-01-31');   // what one customer owes
$books->parties()->receivablesAging('2027-01-31');             // what is overdue, by age
$books->incomeStatement('2027-01-01', '2027-01-31');
$books->balanceSheet('2027-01-31');
$books->reports()->cashFlow('2027-01-01', '2027-01-31');
```

Every report can be returned from a controller as JSON, and has `toCsv()`.

### Different accounts for different cases

To send some sales to another account, add a context to the document and an override to the role. The code stays the same:

```php
$books->roles()->override('sales_revenue', '4102', when: ['category' => 'services']);
```

In `toPosting()`, add `->context('category', $this->category)`. When several overrides match, the one with the most conditions wins.

To use another account for a role everywhere, assign it: `$books->roles()->assign('main_bank', '1110')`.

### Cost centers, branches and projects

```php
$books->dimensions()->create('cost_center', 'Cost center');
$books->dimensions()->addValue('cost_center', 'CAIRO', 'Cairo branch');

$books->reports()->dimensionSummary('cost_center', '2027-01-01', '2027-01-31');
```

In `toPosting()`, add `->dimension('cost_center', 'CAIRO')`, or share a document between several: `->dimension('cost_center', ['CAIRO' => 60, 'ALEX' => 40])`.

### Use the documents of the package

```php
$books->taxes()->create('VAT', 'VAT', '14', from: '2027-01-01');

$document = $books->documents()
    ->invoice($customer)
    ->on('2027-01-10')
    ->dueOn('2027-02-09')
    ->line('Desk', '250', quantity: '2', taxes: ['VAT'])
    ->source($order)
    ->issue();

$document->number; // "INV-2027-000001"
```

`source()` links it to a model of yours, and is optional. `bill()`, `creditNote()` and `debitNote()` work the same way.

## More than one company

Give each company its own books, owned by your own model:

```php
$books = Accounting::createEntity('NILE', 'Nile Foods', 'EGP', owner: $company);
$books->applyChart('general');
$books->periods()->createYear('2027-01-01');

Accounting::for($company); // finds them again
```

Then tell the package which company is in use:

```php
// app/Accounting/CurrentCompany.php
namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;
use MohamedMoussaSoli\Accounting\Contracts\EntityResolver;

class CurrentCompany implements EntityResolver
{
    public function current(): ?Model
    {
        return auth()->user()?->company;
    }
}
```

```php
// config/accounting.php
'entity_resolver' => App\Accounting\CurrentCompany::class,
```

`Accounting::current()` now follows the signed-in user. Jobs and commands have no user, so use `Accounting::for($company)` there.

If every tenant has its own database, set `run_migrations` to `false`, publish the migrations with `php artisan vendor:publish --tag=accounting-migrations`, and move them to the folder of your tenant migrations.

## Foreign currencies

Store the rate of the day, then use the currency as usual:

```php
$books->rates()->set('USD', 'EGP', '50.25', '2027-01-10');
```

The books keep both the foreign amount and its value in the company's currency. When a day has no rate, the latest one from the seven days before it is used (`rates.max_age_days`). Without one, the entry is refused; the package never guesses. To use a rate of your own, add `->rate('50.40')` in `toPosting()`.

Gains and losses are posted when an invoice is paid at another rate. At the end of a month, value what is still open:

```php
$books->revaluation()->post('2027-01-31');
```

This entry is reversed on the next day, so nothing is counted twice when the invoice is paid.

To take rates from another source, implement `Contracts\ExchangeRateProvider` and set it in `rates.provider`.

## Go live

**Opening balances.** Enter what you had on the first day. Whatever does not balance goes to the `opening_balances` account, for your accountant to clear:

```php
$books->openingBalances('2027-01-01')
    ->debit('main_cash', Money::of('10000', 'EGP'))
    ->debit('accounts_receivable', Money::of('2500', 'EGP'), party: $customer, reference: 'OLD-17')
    ->credit('accounts_payable', Money::of('4000', 'EGP'), party: $supplier)
    ->post();
```

**Schedule.** One command posts recurring entries, deferrals, depreciation and loan interest. The other checks that the books are sound:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('accounting:recurring')->daily();
Schedule::command('accounting:verify')->dailyAt('03:00');
```

Both fail with an exit code other than zero when something is wrong, so you can add `->emailOutputOnFailure()`.

**Protection.** The package never changes a posted entry. To stop raw SQL from doing it too, add database triggers:

```bash
php artisan accounting:protect
```

`--drop` removes them.

**The next year.** An entry needs a fiscal year. Create the next one before it starts, and close the old one when its adjustments are done:

```php
$books->periods()->createYear('2028-01-01');

$year = $books->periods()->on('2027-12-31')->fiscalYear;
$books->yearEnd()->close($year);
```

To stop changes to a month that was reported, close its period: `$books->periods()->close($books->periods()->on('2027-01-31'))`.

## Turn features on and off

The `features` list in `config/accounting.php` sets the defaults. A company can differ:

```php
$books->features()->enable('loans');
$books->features()->disable('cheques');
```

These are off until you enable them: `approvals`, `allocations`, `loans` and `consolidation`. A disabled feature refuses new work and keeps its data.

## Extend it

- **A rule in code.** When a table of roles is not enough, implement `Contracts\PostingRule` and put the class name in `rules` instead of the array.
- **Your own check.** Implement `Contracts\PostingHook` and list the class in `posting_hooks`. It runs in the transaction of every entry, and throwing an exception cancels the entry.
- **React after posting.** Listen to `Ledger\Events\JournalEntryPosted`. It is sent after the transaction commits, also for reversals.
- **Who did it.** The audit trail stores the id of the signed-in user. For something else, implement `Contracts\ActorResolver` and set it in `actor_resolver`.

If you rename or move your model classes, define a [morph map](https://laravel.com/docs/eloquent-relationships#custom-polymorphic-types) in your application first. Entries store the class name of your documents and parties, like any polymorphic relation in Laravel.

## When something is refused

Every error the package raises on purpose extends `Exceptions\AccountingException`. Its message says what is wrong, and `context()` gives the details, which Laravel also writes to the log.

| Exception | Usual cause |
|---|---|
| `PostingRuleNotFound` | The event has no rule in `rules`, or its name is spelled differently |
| `InvalidPosting` | `toPosting()` does not give an amount that the rule needs, or gives no date |
| `AlreadyRecorded` | The document changed after it was recorded. Use `rerecord()` |
| `AccountRoleNotMapped` | No account of the chart has that role |
| `ItemSettled` | The document is paid or partly paid. Undo the payment before you change or cancel it |
| `PartyRequired` | An entry reaches a control account without `party()` |
| `ControlAccountProtected` | A manual entry uses a control account. Record a document or a payment instead |
| `PeriodNotFound` | The date is outside every fiscal year. Create the year |
| `PeriodClosed` | The month is closed. Use a later date, or `periods()->reopen()` with a reason |
| `ExchangeRateNotFound` | No rate for that day, or only one that is too old |
| `OutdatedRecord` | Somebody else changed the same record at that moment. Run your transaction again |
| `FeatureDisabled` | The feature is off for this company |

## Update the package

```bash
composer update mohamedmoussasoli/laravel-accounting-engine
```

```bash
php artisan migrate
```

If you published the config, compare it with the one in the package after an update. Laravel only adds missing keys at the top level, so a new key inside `reports` or `finance` does not reach your copy by itself.

## License

The package is open source under the [MIT license](LICENSE).
