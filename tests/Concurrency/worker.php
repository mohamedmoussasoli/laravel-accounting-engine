<?php

declare(strict_types=1);

/*
 * One of several processes that hit the same database at once. Prints one word
 * per attempt: what was posted, or the class of the error.
 *
 * usage: php worker.php <task> <attempts> <start time> <entity>
 */

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\AccountingServiceProvider;
use MohamedMoussaSoli\Accounting\Closing\Models\Allocation;
use MohamedMoussaSoli\Accounting\Closing\Models\RecurringEntry;
use MohamedMoussaSoli\Accounting\Contracts\ActorResolver;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;
use MohamedMoussaSoli\Accounting\Finance\Models\BankStatement;
use MohamedMoussaSoli\Accounting\Finance\Models\Cheque;
use MohamedMoussaSoli\Accounting\Finance\Models\Custody;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;
use MohamedMoussaSoli\Accounting\Finance\Models\Payment;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../../vendor/autoload.php';

$app = Application::create(options: ['extra' => ['providers' => [AccountingServiceProvider::class]]]);
Books::configureDatabase($app->make(Repository::class));

[, $task, $attempts, $startsAt, $entity] = $argv;

$books = Accounting::for($entity);
$one = Money::of('1', 'EGP');
$entry = fn () => $books->journal()->on('2027-01-15')->debit('main_cash', $one)->credit('capital', $one);

$customer = fn () => Customer::query()->firstOrFail();
$invoice = fn () => JournalEntry::query()->where('entity_id', $books->entity->id)->where('memo', 'invoice')->firstOrFail();

$tasks = [
    'post' => fn () => $entry()->post()->number,
    // A host transaction that has already read the ledger, so MySQL gives it an old snapshot.
    'post_in_snapshot' => fn () => DB::transaction(function () use ($entry): string {
        DB::table('acc_journal_entries')->count();
        DB::table('acc_periods')->count();
        usleep(random_int(0, 3000));

        return $entry()->post()->number;
    }),
    'post_twice' => fn () => DB::transaction(function () use ($entry): string {
        $entry()->saveDraft();
        $entry()->post();

        return $entry()->post()->number;
    }),
    'post_and_reverse' => function () use ($books, $entry): string {
        $posted = $entry()->idempotencyKey(bin2hex(random_bytes(8)))->post();
        $books->reverse($posted);

        return $posted->number;
    },
    'same_key' => fn () => $entry()->idempotencyKey('only-once')->post()->number,
    'reverse' => fn () => $books->reverse(JournalEntry::query()->where('type', 'standard')->orderBy('id')->firstOrFail())->number,
    'record_in_snapshot' => fn () => DB::transaction(function () use ($books): string {
        DB::table('acc_journal_entries')->count();
        usleep(random_int(0, 3000));

        return $books->record(Invoice::query()->firstOrFail(), 'issued')->number;
    }),
    'reverse_in_snapshot' => fn () => DB::transaction(function () use ($books): string {
        $entry = JournalEntry::query()->where('type', 'standard')->orderBy('id')->firstOrFail();
        usleep(random_int(0, 3000));

        return $books->reverse($entry)->number;
    }),
    'pay' => fn () => $books->payments()->receive($customer(), $one)->on('2027-01-20')->through('main_cash')->against($invoice())->post()->number,
    'pay_in_snapshot' => fn () => DB::transaction(function () use ($books, $one, $customer, $invoice): string {
        $target = $invoice();
        usleep(random_int(0, 3000));

        return $books->payments()->receive($customer(), $one)->on('2027-01-20')->through('main_cash')->against($target)->post()->number;
    }),
    'pay_same_key' => fn () => $books->payments()->receive($customer(), $one)->on('2027-01-20')->through('main_cash')->against($invoice())->idempotencyKey('only-once')->post()->number,
    'void' => fn () => $books->payments()->void(Payment::query()->where('entity_id', $books->entity->id)->firstOrFail())->number,
    'invoice' => fn () => $books->documents()->invoice($customer(), 'EGP')->on('2027-01-20')->line('A', '1')->issue()->number,
    'same_bill' => fn () => $books->documents()->bill($customer(), 'EGP')->on('2027-01-20')->reference('F-1')->line('A', '1', account: 'inventory')->issue()->number,
    'credit' => fn () => $books->documents()->creditNote(Document::query()->where('entity_id', $books->entity->id)->where('kind', 'invoice')->firstOrFail())->on('2027-01-20')->line('A', '1')->issue()->number,
    'spend' => fn () => $books->journal()->on('2027-01-20')->debit('rent_expense', $one)->credit('main_cash', $one)->post()->status->value,
    'spend_in_snapshot' => fn () => DB::transaction(function () use ($books, $one): string {
        DB::table('acc_journal_entries')->count();
        usleep(random_int(0, 3000));

        return $books->journal()->on('2027-01-'.random_int(16, 31))->debit('rent_expense', $one)->credit('main_cash', $one)->post()->status->value;
    }),
    'transfer_same_key' => fn () => $books->transfers()->send($one)->from('main_cash')->to('main_bank')->on('2027-01-20')->idempotencyKey('only-once')->post()->number,
    'same_cheque' => fn () => $books->cheques()->receive($customer(), $one)->number('77')->on('2027-01-20')->post()->status->value,
    'collect' => fn () => $books->cheques()->collect(Cheque::query()->firstOrFail(), '2027-01-21', 'main_bank')->status->value,
    'bounce' => fn () => $books->cheques()->bounce(Cheque::query()->firstOrFail(), '2027-01-21')->status->value,
    'settle_custody' => fn () => $books->custodies()->settle(Custody::query()->firstOrFail())->on('2027-01-21')->spend('rent_expense', $one)->post()->number,
    'auto_match' => fn () => 'matched '.count($books->bankReconciliation()->autoMatch(BankStatement::query()->firstOrFail())),
    'revalue' => fn () => $books->revaluation()->post('2027-01-31', ['USD' => '50'])?->type->value ?? 'nothing',
    'close_year' => fn () => $books->yearEnd()->close(FiscalYear::query()->firstOrFail())->isClosed() ? 'closed' : 'open',
    'close_year_in_snapshot' => fn () => DB::transaction(function () use ($books): string {
        $year = FiscalYear::query()->firstOrFail();
        usleep(random_int(0, 3000));

        return $books->yearEnd()->close($year)->isClosed() ? 'closed' : 'open';
    }),
    'sell' => fn () => $books->journal()->on('2027-01-20')->debit('main_cash', $one)->credit('sales_revenue', $one)->post()->status->value,
    'run_recurring' => fn () => 'posted '.count($books->recurring()->run('2027-06-30')->entries),
    'skip_recurring' => fn () => $books->recurring()->skip(RecurringEntry::query()->firstOrFail())->name,
    'run_deferrals' => fn () => 'posted '.count($books->deferrals()->run('2027-06-30')->entries),
    'run_depreciation' => fn () => 'posted '.count($books->assets()->depreciate('2027-06-30')->entries),
    'sell_asset' => fn () => $books->assets()->sell(Asset::query()->firstOrFail(), $one, '2027-07-01')->number,
    'run_interest' => fn () => 'posted '.count($books->loans()->accrue('2027-01-31')->entries),
    'pay_loan' => fn () => $books->loans()->pay(Loan::query()->firstOrFail())->on('2027-02-01')->through('main_cash')->id > 0 ? 'paid' : 'nothing',
    'pay_loan_in_snapshot' => fn () => DB::transaction(function () use ($books): string {
        $loan = Loan::query()->firstOrFail();
        DB::table('acc_loan_installments')->count();
        usleep(random_int(0, 3000));

        return $books->loans()->pay($loan)->on('2027-02-01')->through('main_cash')->id > 0 ? 'paid' : 'nothing';
    }),
    'allocate' => fn () => $books->allocations()->post(Allocation::query()->firstOrFail(), '2027-01-01', '2027-01-31')?->status->value ?? 'nothing',
    'submit_same_key' => fn () => $books->approvals()->post($entry()->idempotencyKey('only-once'))->status->value,
    'approve' => function () use ($app, $entity): string {
        $app->instance(ActorResolver::class, new class implements ActorResolver
        {
            public function actorId(): string
            {
                return 'dina';
            }
        });

        return Accounting::for($entity)->approvals()->approve(JournalEntry::query()->firstOrFail())->status->value;
    },
    'reject' => fn () => $books->approvals()->reject(JournalEntry::query()->firstOrFail(), 'x')->status->value,
    'close' => fn () => $books->periods()->close($books->periods()->on('2027-01-15'))->status->value,
];

time_sleep_until((float) $startsAt);

for ($attempt = 0; $attempt < (int) $attempts; $attempt++) {
    try {
        echo $tasks[$task](), "\n";
    } catch (Throwable $exception) {
        echo class_basename($exception), "\n";
        fwrite(STDERR, $exception->getMessage()."\n");
    }
}
