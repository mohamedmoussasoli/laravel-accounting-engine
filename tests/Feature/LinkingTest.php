<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Contracts\EntityResolver;
use MohamedMoussaSoli\Accounting\Contracts\PostingHook;
use MohamedMoussaSoli\Accounting\Contracts\PostingRule;
use MohamedMoussaSoli\Accounting\Core\Models\AuditEvent;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountInUse;
use MohamedMoussaSoli\Accounting\Exceptions\AccountNotPostable;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\AlreadyRecorded;
use MohamedMoussaSoli\Accounting\Exceptions\AmbiguousAccountRole;
use MohamedMoussaSoli\Accounting\Exceptions\EntityNotFound;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidAccount;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPosting;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidPostingRule;
use MohamedMoussaSoli\Accounting\Exceptions\PostingRuleNotFound;
use MohamedMoussaSoli\Accounting\Facades\Accounting;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalLine;
use MohamedMoussaSoli\Accounting\Ledger\Posting\JournalBuilder;
use MohamedMoussaSoli\Accounting\Ledger\Posting\PostingHooks;
use MohamedMoussaSoli\Accounting\Linking\PostingData;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

beforeEach(function () {
    $this->books = Books::open();
    Books::salesRule($this->books);
});

function accountsOf(JournalEntry $entry): array
{
    return $entry->lines()->with('account')->get()->map(fn (JournalLine $line) => [$line->account->code, $line->debit, $line->credit])->all();
}

it('turns an event of a document into an entry', function () {
    $invoice = Invoice::issue();
    $entry = $this->books->record($invoice, 'issued');

    expect(accountsOf($entry))->toBe([['1201', 11400, 0], ['4101', 0, 10000], ['2201', 0, 1400]])
        ->and($entry->source->is($invoice))->toBeTrue()
        ->and($entry->source_event)->toBe('issued')
        ->and($entry->memo)->toBe("INV-{$invoice->id}")
        ->and($entry->entry_date->format('Y-m-d'))->toBe('2027-01-10')
        ->and($entry->lines()->first()->party->is($invoice->customer))->toBeTrue()
        ->and($entry->lines()->first()->reference)->toBe("INV-{$invoice->id}");
});

it('records an event once, and notices when the document changed', function () {
    $invoice = Invoice::issue();
    $entry = $this->books->record($invoice, 'issued');

    expect($this->books->record($invoice, 'issued')->id)->toBe($entry->id);

    // Another rule or a closed period does not make a retry fail.
    $this->books->rules()->define('issued', ['debit' => ['main_cash' => 'gross'], 'credit' => ['sales_revenue' => 'gross']]);
    $this->books->periods()->close($this->books->periods()->on('2027-01-10'));
    expect($this->books->record($invoice, 'issued')->id)->toBe($entry->id);

    $invoice->update(['net' => '200']);
    expect(fn () => $this->books->record($invoice, 'issued'))->toThrow(AlreadyRecorded::class, 'GEN-2027-000001')
        ->and(JournalEntry::query()->count())->toBe(1);
});

it('replaces the entry of an edited document', function () {
    $invoice = Invoice::issue();
    $first = $this->books->record($invoice, 'issued');

    expect($this->books->rerecord($invoice, 'issued')->id)->toBe($first->id);

    $invoice->update(['net' => '200', 'tax' => '28']);
    $second = $this->books->rerecord($invoice, 'issued');

    expect($first->isReversed())->toBeTrue()
        ->and($second->total)->toBe(22800)
        ->and($this->books->record($invoice, 'issued')->id)->toBe($second->id)
        ->and($this->books->balance('1201')->base->amount())->toBe('228.00')
        ->and($this->books->recorder()->current($invoice, 'issued')->id)->toBe($second->id);

    // Back to the first amounts is a new entry, not the reversed one.
    $invoice->update(['net' => '100', 'tax' => '14']);
    expect($this->books->rerecord($invoice, 'issued')->id)->not->toBe($first->id)
        ->and($this->books->balance('1201')->base->amount())->toBe('114.00');
});

it('undoes a cancelled document, once', function () {
    $invoice = Invoice::issue();
    $entry = $this->books->record($invoice, 'issued');
    $reversal = $this->books->unrecord($invoice, 'issued', on: '2027-02-01');

    expect($reversal->reversal_of_id)->toBe($entry->id)
        ->and($reversal->entry_date->format('Y-m-d'))->toBe('2027-02-01')
        ->and($this->books->unrecord($invoice, 'issued'))->toBeNull()
        ->and($this->books->recorder()->current($invoice, 'issued'))->toBeNull()
        ->and($this->books->record($invoice, 'issued')->id)->not->toBe($entry->id)
        ->and($this->books->rerecord(Invoice::issue(), 'issued')->isPosted())->toBeTrue();
});

it('keeps events of one document apart', function () {
    $this->books->rules()->define('paid', ['debit' => ['main_cash' => 'gross'], 'credit' => ['accounts_receivable' => 'gross']]);
    $invoice = Invoice::issue();
    $this->books->record($invoice, 'issued');
    $this->books->record($invoice, 'paid');

    expect($this->books->balance('1201')->base->isZero())->toBeTrue()
        ->and(JournalEntry::query()->pluck('source_event')->all())->toBe(['issued', 'paid']);
});

it('leaves nothing behind when the host transaction fails', function () {
    try {
        DB::transaction(function (): void {
            $this->books->record(Invoice::issue(), 'issued');
            throw new RuntimeException('host failure');
        });
    } catch (RuntimeException) {
    }

    expect(Invoice::query()->count())->toBe(0)->and(JournalEntry::query()->count())->toBe(0);
});

it('needs a saved document', function () {
    $this->books->record(new Invoice, 'issued');
})->throws(InvalidPosting::class, 'must be saved');

it('gives documents their entries', function () {
    [$one, $two, $three] = [Invoice::issue(), Invoice::issue(), Invoice::issue()];
    $this->books->record($one, 'issued');
    $this->books->unrecord($one, 'issued');
    $this->books->record($two, 'issued');

    expect($one->accountingEntries()->count())->toBe(2)
        ->and($three->accountingEntries)->toHaveCount(0)
        ->and(Invoice::query()->with('accountingEntries')->orderBy('id')->get()->map(fn (Invoice $invoice) => $invoice->accountingEntries->count())->all())->toBe([2, 1, 0])
        ->and(Invoice::query()->withCount('accountingEntries')->orderBy('id')->pluck('accounting_entries_count')->map(intval(...))->all())->toBe([2, 1, 0])
        ->and(Invoice::query()->doesntHave('accountingEntries')->pluck('id')->all())->toBe([$three->id])
        ->and((new Invoice)->accountingEntries()->getParentKey())->toBeNull();
});

// ---- rules

it('takes the rule of the entity, then of the config', function () {
    config(['accounting.rules' => ['issued' => ['debit' => ['main_cash' => 'gross'], 'credit' => ['sales_revenue' => ['net', 'tax']]]]]);
    $invoice = Invoice::issue();

    expect(accountsOf($this->books->record($invoice, 'issued'))[0][0])->toBe('1201');

    $this->books->rules()->forget('issued');
    $this->books->rules()->forget('issued');
    $this->books->unrecord($invoice, 'issued');

    expect(accountsOf($this->books->record($invoice, 'issued')))->toBe([['1101', 11400, 0], ['4101', 0, 10000], ['4101', 0, 1400]])
        ->and(fn () => $this->books->record($invoice, 'shipped'))->toThrow(PostingRuleNotFound::class, '[shipped]');
});

it('posts to the journal of the rule', function () {
    $this->books->journals()->create('SAL', 'Sales');
    $this->books->rules()->define('issued', ['journal' => 'SAL', 'debit' => ['main_cash' => 'net'], 'credit' => ['sales_revenue' => 'net']]);

    expect($this->books->record(Invoice::issue(), 'issued')->number)->toBe('SAL-2027-000001');
});

it('accepts a rule in code', function () {
    $rule = new class implements PostingRule
    {
        public function apply(PostingData $data, JournalBuilder $entry): void
        {
            $entry->debit('main_cash', $data->amounts('gross')[0]->money)->credit('sales_revenue', $data->amounts('gross')[0]->money);
        }
    };
    config(['accounting.rules' => ['paid' => $rule::class]]);

    expect(accountsOf($this->books->record(Invoice::issue(), 'paid')))->toBe([['1101', 11400, 0], ['4101', 0, 11400]]);
});

it('refuses an unusable rule', function (mixed $definition) {
    config(['accounting.rules' => ['paid' => $definition]]);

    expect(fn () => $this->books->record(Invoice::issue(), 'paid'))->toThrow(InvalidPostingRule::class);

    if (is_array($definition)) {
        expect(fn () => $this->books->rules()->define('paid', $definition))->toThrow(InvalidPostingRule::class);
    }
})->with([
    'no credit' => [['debit' => ['main_cash' => 'gross']]],
    'empty debit' => [['debit' => [], 'credit' => ['main_cash' => 'gross']]],
    'list instead of roles' => [['debit' => ['gross'], 'credit' => ['main_cash' => 'gross']]],
    'no amount names' => [['debit' => ['main_cash' => []], 'credit' => ['main_cash' => 'gross']]],
    'formula' => [['debit' => ['main_cash' => 5], 'credit' => ['main_cash' => 'gross']]],
    'unknown key' => [['debit' => ['main_cash' => 'gross'], 'credit' => ['main_cash' => 'gross'], 'when' => 'x']],
    'journal' => [['debit' => ['main_cash' => 'gross'], 'credit' => ['main_cash' => 'gross'], 'journal' => 5]],
    'not a rule class' => [Customer::class],
    'not a class' => ['nothing'],
]);

it('validates event names', function () {
    $this->books->rules()->define('Bad Event', ['debit' => ['main_cash' => 'net'], 'credit' => ['capital' => 'net']]);
})->throws(InvalidPostingRule::class, 'event name');

// ---- posting data

/** Posts whatever the test puts in it. */
function document(Closure $data): Invoice
{
    $document = new class extends Invoice
    {
        protected $table = 'invoices';

        public static ?Closure $data = null;

        public function toPosting(string $event): PostingData
        {
            return (self::$data)(PostingData::make()->on('2027-01-10')->currency('EGP'));
        }
    };
    $document::$data = $data;
    $document->fill(['customer_id' => 1, 'issued_on' => '2027-01-10', 'currency' => 'EGP', 'net' => '1', 'tax' => '0'])->save();

    return $document;
}

it('makes one line per amount, with its own account and dimensions', function () {
    $this->books->rules()->define('sold', ['debit' => ['main_cash' => 'gross'], 'credit' => ['sales_revenue' => 'net', 'vat_output' => 'tax']]);
    $this->books->roles()->override('sales_revenue', '4102', ['category' => 'service']);
    $this->books->dimensions()->create('branch', 'Branch');
    $this->books->dimensions()->addValue('branch', 'CAI', 'Cairo');
    $this->books->dimensions()->addValue('branch', 'ALX', 'Alexandria');

    $entry = $this->books->record(document(fn (PostingData $data) => $data->memo('Mixed')->dimension('branch', 'CAI')
        ->amount('net', '60', description: 'Goods')
        ->amount('net', '40', context: ['category' => 'service'], dimensions: ['branch' => 'ALX'], dueOn: '2027-03-01')
        ->amount('tax', 0)
        ->amount('tax', null)
        ->amount('gross', egp('100'))), 'sold');

    expect(accountsOf($entry))->toBe([['1101', 10000, 0], ['4101', 0, 6000], ['4102', 0, 4000]])
        ->and($entry->memo)->toBe('Mixed')
        ->and($entry->lines()->with('dimensions.value')->get()->map(fn (JournalLine $line) => [$line->dimensions->implode('value.code', ','), $line->description, $line->due_on?->format('Y-m-d')])->all())
        ->toBe([['CAI', null, null], ['CAI', 'Goods', null], ['ALX', null, '2027-03-01']]);
});

it('uses the rate and the due date of the document', function () {
    $entry = $this->books->record(document(fn (PostingData $data) => $data->currency('USD')->party(Customer::query()->create(['name' => 'x']))->rate(ExchangeRate::of('USD', 'EGP', '50', '2027-01-09'))
        ->dueOn('2027-02-09')->amount('net', '10')->amount('tax', '0')->amount('gross', '10')), 'issued');

    expect($entry->total)->toBe(50000)
        ->and($entry->lines()->first()->due_on->format('Y-m-d'))->toBe('2027-02-09')
        ->and($entry->lines()->first()->rate_date->format('Y-m-d'))->toBe('2027-01-09');
});

it('refuses incomplete data', function (Closure $data, string $message) {
    expect(fn () => $this->books->record(document($data), 'issued'))->toThrow(InvalidPosting::class, $message);
})->with([
    'missing amount' => [fn ($data) => $data->party(Customer::query()->create(['name' => 'x']))->amount('gross', '1'), 'needs the amount [net]'],
    'nothing' => [fn ($data) => $data, 'It gives: nothing'],
    'no date' => [fn ($data) => PostingData::make()->currency('EGP')->amount('gross', '1'), 'needs a date'],
    'no currency' => [fn ($data) => PostingData::make()->on('2027-01-01')->amount('gross', '1'), 'Set the currency'],
]);

it('recognises a change in anything that matters', function (Closure $change) {
    $base = fn () => PostingData::make()->on('2027-01-10')->currency('EGP')->amount('net', '1');
    $other = $change($base());

    expect($other->fingerprint())->not->toBe($base()->fingerprint())->and($base()->memo('x')->fingerprint())->toBe($base()->fingerprint());
})->with([
    [fn (PostingData $data) => $data->on('2027-01-11')],
    [fn (PostingData $data) => $data->party(new Customer(['id' => 5]))],
    [fn (PostingData $data) => $data->rate('48')],
    [fn (PostingData $data) => $data->rate(ExchangeRate::of('USD', 'EGP', '48', '2027-01-01'))],
    [fn (PostingData $data) => $data->reference('x')],
    [fn (PostingData $data) => $data->dueOn('2027-01-11')],
    [fn (PostingData $data) => $data->dimension('branch', 'CAI')],
    [fn (PostingData $data) => $data->context('category', 'food')],
    [fn (PostingData $data) => $data->amount('net', '1')],
    [fn (PostingData $data) => $data->amount('tax', '1')],
]);

// ---- account overrides

it('prefers the override that matches the most', function () {
    $roles = $this->books->roles();
    $roles->override('sales_revenue', '4102', ['category' => 'food']);
    $roles->override('sales_revenue', '4201', ['branch' => 'CAI', 'category' => 'food']);
    $roles->override('sales_revenue', '4301', ['party' => (new Customer)->getMorphClass().':9']);

    $code = fn (array $context) => $roles->resolve('sales_revenue', $context)->code;

    expect($code([]))->toBe('4101')
        ->and($code(['category' => 'toys']))->toBe('4101')
        ->and($code(['branch' => 'CAI']))->toBe('4101')
        ->and($code(['category' => 'food', 'branch' => 'ALX']))->toBe('4102')
        ->and($code(['category' => 'food', 'branch' => 'CAI']))->toBe('4201')
        ->and($code(['party' => (new Customer)->getMorphClass().':9']))->toBe('4301')
        ->and(fn () => $code(['category' => 'food', 'party' => (new Customer)->getMorphClass().':9']))->toThrow(AmbiguousAccountRole::class, '4102, 4301');

    $roles->override('sales_revenue', '4191', ['category' => 'food', 'branch' => 'CAI']);
    expect($code(['category' => 'food', 'branch' => 'CAI']))->toBe('4191');

    $roles->removeOverride('sales_revenue', ['branch' => 'CAI', 'category' => 'food']);
    $roles->removeOverride('sales_revenue', ['branch' => 'CAI', 'category' => 'food']);
    expect($code(['category' => 'food', 'branch' => 'CAI']))->toBe('4102');
});

it('gives a party its own control account through the document', function () {
    $this->books->accounts()->create('1202', 'Key accounts', AccountType::Asset, parent: '1200', control: true);
    $invoice = Invoice::issue();
    $this->books->roles()->override('accounts_receivable', '1202', ['party' => $invoice->customer->getMorphClass().':'.$invoice->customer->getKey()]);

    expect(accountsOf($this->books->record($invoice, 'issued'))[0][0])->toBe('1202')
        ->and(accountsOf($this->books->record(Invoice::issue(), 'issued'))[0][0])->toBe('1201');
});

it('validates overrides', function () {
    $roles = $this->books->roles();
    $roles->override('sales_revenue', '4102', ['category' => 'food']);

    expect(fn () => $roles->override('nothing', '4102', ['a' => 'b']))->toThrow(AccountRoleNotMapped::class)
        ->and(fn () => $roles->override('sales_revenue', '4000', ['a' => 'b']))->toThrow(AccountNotPostable::class)
        ->and(fn () => $roles->override('sales_revenue', '4102', []))->toThrow(InvalidAccount::class)
        ->and(function () {
            DB::table('acc_account_roles')->where('role', 'service_revenue')->delete();
            $this->books->accounts()->delete('4102');
        })->toThrow(AccountInUse::class);
});

// ---- current entity and hooks

it('knows the only company, or asks the application', function () {
    expect(Accounting::current()->entity->code)->toBe('ACME');

    Books::open('OTHER');
    expect(fn () => Accounting::current())->toThrow(EntityNotFound::class, 'several');

    app()->bind(EntityResolver::class, fn () => new class implements EntityResolver
    {
        public function current(): string
        {
            return 'OTHER';
        }
    });
    expect(Accounting::current()->entity->code)->toBe('OTHER');
});

it('says so when there is no company at all', function () {
    DB::table('acc_entities')->where('id', '<', 0)->delete();
    app()->bind(EntityResolver::class, fn () => new class implements EntityResolver
    {
        public function current(): null
        {
            return null;
        }
    });

    Accounting::current();
})->throws(EntityNotFound::class, 'no current');

it('lets a hook work in the same transaction and cancel the entry', function () {
    $hook = new class implements PostingHook
    {
        public static int $calls = 0;

        public function posted(Entity $entity, JournalEntry $entry): void
        {
            self::$calls++;

            if ($entry->total > 100_00) {
                throw new RuntimeException('over budget');
            }
        }
    };
    config(['accounting.posting_hooks' => [$hook::class]]);
    app()->forgetInstance(PostingHooks::class);
    $books = Accounting::for('ACME');
    $post = fn (string $amount) => $books->journal()->on('2027-01-10')->debit('main_cash', egp($amount))->credit('capital', egp($amount))->post();

    expect($post('100')->isPosted())->toBeTrue()
        ->and(fn () => $post('100.01'))->toThrow(RuntimeException::class, 'over budget')
        ->and($hook::$calls)->toBe(2)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and($post('5')->number)->toBe('GEN-2027-000002');
});

it('records which accounts a role was given', function () {
    $last = AuditEvent::query()->max('id');
    $roles = $this->books->roles();
    $roles->override('sales_revenue', '4102', ['category' => 'food', 'branch' => 'CAI']);
    $roles->override('other_income', '4102', ['category' => 'food']);
    $roles->removeOverride('sales_revenue', ['category' => 'food']);
    $roles->removeOverride('sales_revenue', ['category' => 'food', 'branch' => 'CAI']);

    $when = ['branch' => 'CAI', 'category' => 'food'];
    expect(AuditEvent::query()->where('id', '>', $last)->orderBy('id')->get()->map(fn ($event) => [$event->event, $event->payload])->all())->toEqual([
        ['account_role.overridden', ['role' => 'sales_revenue', 'account' => '4102', 'when' => $when]],
        ['account_role.overridden', ['role' => 'other_income', 'account' => '4102', 'when' => ['category' => 'food']]],
        ['account_role.override_removed', ['role' => 'sales_revenue', 'when' => $when]],
    ]);
});
