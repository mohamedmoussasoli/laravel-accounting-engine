<?php

declare(strict_types=1);

use Brick\Math\BigInteger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MohamedMoussaSoli\Accounting\Budgeting\BudgetControl;
use MohamedMoussaSoli\Accounting\Closing\DeferralKind;
use MohamedMoussaSoli\Accounting\Closing\Frequency;
use MohamedMoussaSoli\Accounting\Core\Features\Feature;
use MohamedMoussaSoli\Accounting\Core\Features\FeatureRegistry;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\CurrencyRepository;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Finance\Banking\StatementRow;
use MohamedMoussaSoli\Accounting\Finance\Loans\LoanTerms;
use MohamedMoussaSoli\Accounting\Ledger\Charts\ChartTemplates;
use MohamedMoussaSoli\Accounting\Ledger\Enums\AccountType;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;

/*
 * Hosts show the messages and log the context, so both are part of the API.
 */

beforeEach(function () {
    $this->books = Books::open();
    $this->entry = fn (string $on = '2027-01-15') => $this->books->journal()->on($on)->debit('main_cash', egp('5'))->credit('capital', egp('5'));
});

function failure(Closure $act): array
{
    try {
        $act();
    } catch (AccountingException $exception) {
        return [$exception->getMessage(), $exception->context()];
    }

    throw new LogicException('Nothing was thrown.');
}

it('explains what went wrong', function (Closure $act, string $message, array $context = []) {
    $first = null;
    Event::listen('eloquent.created: '.JournalEntry::class, function (JournalEntry $entry) use (&$first) {
        $first ??= $entry->id;
    });

    [$actual, $actualContext] = failure($act->bindTo($this));
    $context = array_map(fn (mixed $value) => $value === 'first' ? $first : $value, $context);
    expect($actual)->toBe($message)->and($actualContext)->toBe($context);
})->with([
    'money too large' => [fn () => Money::ofMinor('9223372036854775808', 'EGP'), 'The amount is too large to be stored.', ['minor' => '9223372036854775808']],
    'money as a float' => [fn () => Money::of(1.5, 'EGP'), 'Pass the amount as a string, an integer or a BigNumber, not as float.'],
    'no parts' => [fn () => egp('1')->split(0), 'Money can only be split into one part or more.', ['parts' => 0]],
    'bad ratio' => [fn () => egp('1')->allocate(['x']), '[x] is not a valid ratio.', ['ratio' => 'x']],
    'negative ratio' => [fn () => egp('1')->allocate([1, -1]), 'A ratio cannot be negative.', ['ratio' => -1]],
    'mixed currencies' => [fn () => egp('1')->plus(usd('1')), 'Cannot combine EGP with USD.', ['expected' => 'EGP', 'actual' => 'USD']],
    'currency code' => [fn () => new Currency('eg p', 2), '[eg p] is not a valid currency code.', ['currency' => 'eg p']],
    'currency decimals' => [fn () => new Currency('ABC', -1), 'Currency [ABC] must have between 0 and 8 decimals.', ['currency' => 'ABC', 'minor_units' => -1]],
    'currency in use' => [fn () => DB::transaction(function () {
        app(CurrencyRepository::class)->lock(Currency::of('EGP'));
        app(CurrencyRepository::class)->lock(new Currency('EGP', 3));
    }), 'Currency [EGP] is in use with 2 decimals and cannot change to 3.', ['currency' => 'EGP', 'stored' => 2, 'configured' => 3]],
    'date' => [fn () => LedgerDate::parse('2027-02-30'), '[2027-02-30] is not a valid date. Use the Y-m-d format.', ['date' => '2027-02-30']],

    'rate as a float' => [fn () => ExchangeRate::of('USD', 'EGP', 1.5, '2027-01-01'), 'Pass the rate as a string, an integer or a BigNumber, not as float.'],
    'rate of zero' => [fn () => ExchangeRate::of('USD', 'EGP', '0', '2027-01-01'), 'The rate [0] is out of range.', ['rate' => '0']],
    'rate for other money' => [fn () => ExchangeRate::of('USD', 'EGP', '1', '2027-01-01')->convert(egp('1')), 'A USD rate cannot convert EGP.', ['expected' => 'USD', 'actual' => 'EGP']],
    'rates that do not meet' => [fn () => ExchangeRate::of('USD', 'EGP', '1', '2027-01-01')->through(ExchangeRate::of('USD', 'EUR', '1', '2027-01-01')), 'A rate to EGP cannot continue with a rate from USD.', ['expected' => 'EGP', 'actual' => 'USD']],
    'rate of one currency' => [fn () => $this->books->rates()->set('EGP', 'EGP', '1', '2027-01-01'), 'A rate needs two different currencies.', ['currency' => 'EGP']],
    'no rate' => [fn () => $this->books->rates()->find('USD', 'EGP', '2027-01-01'), 'No spot rate from USD to EGP for 2027-01-01 or the 7 days before it.', ['entity' => 'ACME', 'from' => 'USD', 'to' => 'EGP', 'date' => '2027-01-01', 'type' => 'spot']],

    'feature twice' => [function () {
        $registry = new FeatureRegistry;
        $registry->register(new Feature('a'));
        $registry->register(new Feature('a'));
    }, 'Feature [a] is already registered.', ['feature' => 'a']],
    'feature unknown' => [fn () => $this->books->features()->enable('magic'), 'Unknown feature [magic].', ['feature' => 'magic']],
    'feature off' => [function () {
        $this->books->features()->disable('taxes');
        $this->books->features()->ensure('taxes');
    }, 'Feature [taxes] is disabled for entity [ACME].', ['feature' => 'taxes', 'entity' => 'ACME']],
    'feature needed' => [function () {
        $this->books->features()->disable('receivables');
        $this->books->features()->disable('payables');
    }, 'Feature [payables] is required by [payments].', ['feature' => 'payables', 'required_by' => 'payments']],
    'feature needs' => [function () {
        foreach (['payments', 'receivables', 'payables'] as $feature) {
            $this->books->features()->disable($feature);
        }

        $this->books->features()->enable('payments');
    }, 'Feature [payments] needs [receivables or payables] to be enabled first.', ['feature' => 'payments', 'requires' => 'receivables or payables']],

    'account code' => [fn () => $this->books->accounts()->create('no spaces', 'X', AccountType::Asset), '[no spaces] is not a valid account code.', ['account' => 'no spaces']],
    'account taken' => [fn () => $this->books->accounts()->create('1101', 'X', AccountType::Asset), 'Account code [1101] is already used.', ['account' => '1101']],
    'account renamed to another' => [fn () => $this->books->accounts()->update('1102', ['code' => '1101']), 'Account code [1101] is already used.', ['account' => '1101']],
    'account attributes' => [fn () => $this->books->accounts()->update('1102', ['colour' => 'red', 'id' => 5]), 'These account attributes cannot be edited: colour, id.'],
    'account group and control' => [fn () => $this->books->accounts()->create('9', 'X', AccountType::Asset, group: true, control: true), 'Account [9] cannot be both a group and a control account.', ['account' => '9']],
    'account with children' => [fn () => $this->books->accounts()->update('5200', ['is_group' => false]), 'Account [5200] has child accounts that depend on its type and level.', ['account' => '5200']],
    'account below a leaf' => [fn () => $this->books->accounts()->create('9', 'X', AccountType::Asset, parent: '1101'), 'Account [9] cannot be placed there: its parent is not a group account.', ['account' => '9']],
    'account in use' => [function () {
        ($this->entry)()->post();
        $this->books->accounts()->delete('1101');
    }, 'Account [1101] cannot be deleted: it has journal lines.', ['account' => '1101']],
    'account changed in use' => [function () {
        ($this->entry)()->post();
        $this->books->accounts()->update('1101', ['is_control' => true]);
    }, 'Account [1101] has journal lines, so its type, side, currency, level and control setting cannot change.', ['account' => '1101']],
    'account unknown' => [fn () => $this->books->account('9'), 'Entity [ACME] has no account [9].', ['entity' => 'ACME', 'account' => '9']],
    'account of another entity' => [fn () => Books::open('OTHER')->accounts()->resolve($this->books->account('1101')), 'Account [1101] does not belong to entity [OTHER].', ['entity' => 'OTHER', 'account' => '1101']],
    'account deleted' => [function () {
        $account = $this->books->account('1102');
        DB::table('acc_account_roles')->where('account_id', $account->id)->delete();
        $this->books->accounts()->delete($account);
        $this->books->accounts()->update($account, ['name' => 'X']);
    }, 'Account [1102] no longer exists.', ['account' => '1102']],
    'role name' => [fn () => $this->books->roles()->assign('No', '1101'), '[No] is not a valid account role.', ['role' => 'No']],
    'party role without a control account' => [function () {
        $this->books->roles()->assign('accounts_receivable', '1101');
        $this->books->documents()->invoice(Customer::query()->create(['name' => 'Ali']))->on('2027-01-10')->line('A', '1')->issue();
    }, 'The role [accounts_receivable] leads to account [1101], which must be a control account so that open items are kept for it.', ['entity' => 'ACME', 'role' => 'accounts_receivable', 'account' => '1101']],

    'journal code' => [fn () => $this->books->journals()->create('gen', 'X'), '[gen] is not a valid journal code. Use capital letters and digits.', ['journal' => 'gen']],
    'journal taken' => [fn () => $this->books->journals()->create('GEN', 'X'), 'Journal code [GEN] is already used.', ['journal' => 'GEN']],
    'journal unknown' => [fn () => $this->books->journal('X')->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->post(), 'Entity [ACME] has no journal [X].', ['entity' => 'ACME', 'journal' => 'X']],

    'year length' => [fn () => $this->books->periods()->createYear('2028-01-01', months: 25), 'A fiscal year must have 1 to 18 months that divide evenly into its periods.', ['months' => 25, 'period_months' => 1]],
    'year clash' => [fn () => $this->books->periods()->createYear('2027-06-01', name: 'New'), 'Fiscal year [New] clashes with [2027].', ['year' => 'New', 'existing' => '2027']],
    'no period' => [fn () => ($this->entry)('2030-01-01')->post(), 'Entity [ACME] has no period on 2030-01-01.', ['entity' => 'ACME', 'date' => '2030-01-01', 'adjusting' => false]],
    'period reopened without reason' => [fn () => $this->books->periods()->reopen($this->books->periods()->on('2027-01-01'), ' '), 'Give a reason for reopening a closed period.'],
    'period of another entity' => [fn () => Books::open('OTHER')->periods()->close($this->books->periods()->on('2027-01-01')), 'The period does not belong to entity [OTHER].', ['entity' => 'OTHER']],
    'period with drafts' => [function () {
        ($this->entry)()->saveDraft();
        $this->books->periods()->close($this->books->periods()->on('2027-01-01'));
    }, 'Period [2027/1] still has 1 draft entries. Post or delete them first.', ['period' => '2027/1', 'drafts' => 1]],

    'entry too short' => [fn () => $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('1'))->post(), 'An entry needs at least two lines.', ['lines' => 1]],
    'entry unbalanced' => [fn () => $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('2'))->credit('capital', egp('1'))->post(), 'The entry does not balance. Debits are higher by 1.00 EGP.', ['difference' => '1.00 EGP']],
    'base with a rate' => [fn () => $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('1'), rate: '2')->credit('capital', egp('1'))->post(), 'A line in the base currency cannot have a rate other than 1.', ['rate' => '2']],
    'base with another base' => [fn () => $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('1'), base: egp('2'))->credit('capital', egp('1'))->post(), 'A line in the base currency cannot have a different base amount.', ['amount' => '1.00 EGP', 'base' => '2.00 EGP']],
    'draft gone' => [function () {
        $draft = ($this->entry)()->saveDraft();
        $this->books->ledger()->deleteDraft($draft);
        $this->books->ledger()->postDraft($draft);
    }, 'The draft no longer exists.', ['entry' => 'first']],
    'reversed too early' => [function () {
        $this->books->reverse(($this->entry)()->post(), '2027-01-14');
    }, 'An entry cannot be reversed before its own date.', ['entry' => 'first', 'entry_date' => '2027-01-15', 'date' => '2027-01-14']],
    'key used again' => [function () {
        ($this->entry)()->idempotencyKey('k')->post();
        ($this->entry)('2027-01-16')->idempotencyKey('k')->post();
    }, 'The idempotency key [k] was already used for a different entry.', ['key' => 'k', 'entry' => 'first']],
    'entry changed' => [fn () => ($this->entry)()->post()->update(['memo' => 'X']), 'Entry [GEN-2027-000001] is posted and cannot change. Reverse it instead.', ['entry' => 'first']],
    'line changed' => [fn () => ($this->entry)()->post()->lines()->first()->update(['description' => 'X']), 'The lines of a posted entry cannot change. Reverse the entry instead.', ['entry' => 'first']],
    'report backwards' => [fn () => $this->books->trialBalance('2027-02-01', '2027-01-01'), 'A report cannot start after it ends.', ['from' => '2027-02-01', 'to' => '2027-01-01']],
]);

it('says what is wrong with an amount or a rate', function () {
    expect(failure(fn () => Money::of('1.005', 'EGP')))->sequence(
        fn ($message) => $message->toStartWith('[1.005] is not a valid EGP amount: '),
        fn ($context) => $context->toBe(['amount' => '1.005', 'currency' => 'EGP']),
    )->and(failure(fn () => ExchangeRate::of('USD', 'EGP', 'abc', '2027-01-01')))->sequence(
        fn ($message) => $message->toStartWith('[abc] is not a valid rate: '),
        fn ($context) => $context->toBe(['rate' => 'abc']),
    );
});

it('accepts a big number as a rate, up to the limit of the column', function () {
    $rate = fn (mixed $value) => ExchangeRate::of('USD', 'EGP', $value, '2027-01-01')->toDecimal();

    expect($rate(BigInteger::of(3)))->toBe('3')
        ->and($rate(3))->toBe('3')
        ->and($rate('999999999999999999'))->toBe('999999999999999999')
        ->and(failure(fn () => $rate('1000000000000000000'))[0])->toBe('The rate [1000000000000000000] is out of range.');
});

it('mentions the age limit of a rate only when there is one', function () {
    config(['accounting.rates.max_age_days' => null]);

    expect(failure(fn () => $this->books->rates()->find('USD', 'EGP', '2027-01-01'))[0])->toBe('No spot rate from USD to EGP for 2027-01-01.');
});

it('uses the pivot only between two other currencies', function () {
    config(['accounting.rates.pivot' => 'USD']);
    $asked = [];
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-01');
    $this->books->rates()->set('EUR', 'USD', '1.1', '2027-01-01');
    DB::listen(function ($query) use (&$asked) {
        str_contains($query->sql, 'exchange_rates') && $asked[] = implode('>', array_slice($query->bindings, 2, 2));
    });

    expect($this->books->rates()->find('EUR', 'EGP', '2027-01-01')->toDecimal())->toBe('55');
    $asked = [];
    failure(fn () => $this->books->rates()->find('USD', 'KWD', '2027-01-01'));
    failure(fn () => $this->books->rates()->find('KWD', 'USD', '2027-01-01'));
    expect($asked)->toHaveCount(4);
});

it('keeps the history of shared rates apart from an entity', function () {
    $this->books->rates()->set('USD', 'EGP', '50', '2027-01-01');
    $this->books->rates()->set('EUR', 'EGP', '55', '2027-01-01', shared: true);

    expect(DB::table('acc_audit_events')->where('event', 'exchange_rate.set')->orderBy('id')->pluck('entity_id')->all())->toBe([$this->books->entity->id, null]);
});

it('tells the sign of the smallest amount', function () {
    expect(Money::ofMinor(-1, 'EGP')->isNegative())->toBeTrue()
        ->and(Money::ofMinor(1, 'EGP')->isPositive())->toBeTrue()
        ->and(Money::ofMinor(0, 'EGP')->isNegative())->toBeFalse()
        ->and(egp('1')->split(1))->toHaveKey(0)->toHaveCount(1);
});

it('falls back to a name that exists', function () {
    config(['app.fallback_locale' => 'ar']);
    app()->setLocale('fr');
    $name = fn (array $names) => $this->books->account('1101')->fill(['name' => $names])->displayName();

    expect($name(['en' => 'Cash', 'ar' => 'خزينة']))->toBe('خزينة')
        ->and($name(['en' => 'Cash']))->toBe('Cash')
        ->and($name([]))->toBe('')
        ->and($name(['fr' => 'Caisse', 'ar' => 'خزينة']))->toBe('Caisse');
});

it('writes dates and flags in a stable form', function () {
    $entry = ($this->entry)()->post()->refresh();

    expect($entry->toArray()['entry_date'])->toBe('2027-01-15')
        ->and(JournalEntry::query()->first()->is_adjusting)->toBeFalse()
        ->and($this->books->account('1101')->is_control)->toBeFalse();
});

it('records who changed the chart, and only real changes', function () {
    $events = fn () => DB::table('acc_audit_events')->whereIn('event', ['account.updated', 'account.deleted'])->orderBy('id')->get()->map(fn ($event) => [$event->event, json_decode($event->payload, true)])->all();
    $this->books->accounts()->update('1101', ['is_active' => true]);
    expect($events())->toBe([]);

    $spare = $this->books->accounts()->create('9', 'Spare', AccountType::Asset);
    $this->books->accounts()->update($spare, ['code' => '99']);
    $this->books->accounts()->delete('99');
    expect($events())->toBe([['account.updated', ['changes' => ['code' => '99']]], ['account.deleted', ['code' => '99']]]);
});

it('adds the currencies of an account up in order', function () {
    $post = fn ($amount, ?string $rate = null) => $this->books->journal()->on('2027-01-15')->debit('main_cash', $amount, rate: $rate)->credit('capital', $amount, rate: $rate)->post();
    $post(usd('1'), '50');
    $post(egp('2'));
    $post(usd('3'), '50');

    $this->books->journal()->on('2027-01-15')->debit('main_bank', usd('4'), rate: '50')->credit('capital', usd('4'), rate: '50')->post();
    $balance = $this->books->balance('1100');

    expect(array_keys($balance->byCurrency))->toBe(['EGP', 'USD'])
        ->and($balance->in('USD')->amount())->toBe('8.00')
        ->and($balance->base->amount())->toBe('402.00');
});

it('tells which document, payment or tax went wrong', function (Closure $case) {
    $this->ali = Customer::query()->create(['name' => 'Ali']);
    $this->books->taxes()->create('VAT', 'VAT', '14', '2027-01-01');
    $this->sell = fn (string $price = '10') => $this->books->documents()->invoice($this->ali)->on('2027-01-10')->line('A', $price);
    $this->pay = fn ($amount) => $this->books->payments()->receive($this->ali, $amount)->on('2027-01-10')->through('main_cash');
    [$act, $context] = $case->bindTo($this)();

    expect(failure($act)[1])->toBe($context);
})->with([
    'price below zero' => [fn () => [fn () => ($this->sell)('-1')->issue(), ['line' => 'A', 'price' => '-1', 'quantity' => '1']]],
    'price as text' => [fn () => [fn () => ($this->sell)('x')->issue(), ['price' => 'x']]],
    'long price' => [fn () => [fn () => ($this->sell)(str_repeat('1', 41))->issue(), ['price' => str_repeat('1', 41)]]],
    'discount currency' => [fn () => [fn () => ($this->sell)()->discount(usd('1'))->issue(), ['expected' => 'EGP', 'actual' => 'USD']]],
    'party of a document' => [fn () => [fn () => $this->books->documents()->invoice(new Customer)->on('2027-01-10')->line('A', '1')->issue(), ['model' => Customer::class]]],
    'due before' => [fn () => [fn () => ($this->sell)()->dueOn('2027-01-09')->issue(), ['due_on' => '2027-01-09']]],
    'purchase without account' => [fn () => [fn () => $this->books->documents()->bill($this->ali)->on('2027-01-10')->line('Desk', '1')->issue(), ['line' => 'Desk']]],
    'document of another entity' => [function () {
        $invoice = ($this->sell)()->issue();

        return [fn () => Books::open('OTHER')->documents()->void($invoice), ['entity' => 'OTHER', 'document' => $invoice->id]];
    }],
    'document with notes' => [function () {
        $invoice = ($this->sell)()->issue();
        $this->books->documents()->creditNote($invoice)->on('2027-01-10')->line('A', '0.01')->issue();

        return [fn () => $this->books->documents()->void($invoice), ['document' => $invoice->id]];
    }],
    'void document' => [function () {
        $invoice = $this->books->documents()->void(($this->sell)()->issue());

        return [fn () => $this->books->documents()->void($invoice), ['document' => $invoice->id]];
    }],
    'note of the wrong kind' => [function () {
        $invoice = ($this->sell)()->issue();

        return [fn () => $this->books->documents()->debitNote($invoice), ['document' => $invoice->id]];
    }],
    'note above the original' => [function () {
        $invoice = ($this->sell)()->issue();

        return [fn () => $this->books->documents()->creditNote($invoice)->on('2027-01-10')->line('A', '11')->issue(), ['document' => $invoice->id]];
    }],
    'reference twice' => [function () {
        $bill = fn () => $this->books->documents()->bill($this->ali)->on('2027-01-10')->reference('F-1')->line('A', '1', account: 'inventory')->issue();
        $bill();

        return [$bill, ['reference' => 'F-1']];
    }],
    'key of another document' => [function () {
        $invoice = ($this->sell)()->idempotencyKey('k')->issue();

        return [fn () => ($this->sell)('11')->idempotencyKey('k')->issue(), ['key' => 'k', 'document' => $invoice->id]];
    }],
    'credit limit' => [function () {
        ($this->sell)('3')->issue();
        $this->books->creditLimits()->set($this->ali, egp('5'));

        return [fn () => ($this->sell)()->issue(), ['limit' => '5.00 EGP', 'used' => '3.00 EGP', 'amount' => '10.00 EGP']];
    }],
    'currency of a limit' => [fn () => [fn () => $this->books->creditLimits()->set($this->ali, usd('5')), ['expected' => 'EGP', 'actual' => 'USD']]],

    'party of a payment' => [fn () => [fn () => $this->books->payments()->receive(new Customer, egp('1'))->on('2027-01-10')->through('main_cash')->post(), ['model' => Customer::class]]],
    'currency of a deduction' => [fn () => [fn () => ($this->pay)(egp('1'))->deduct('bank_charges', usd('1'))->post(), ['expected' => 'EGP', 'actual' => 'USD']]],
    'refund of nothing' => [fn () => [fn () => $this->books->payments()->refundTo($this->ali, egp('1'))->on('2027-01-10')->through('main_cash')->post(), ['left' => '1.00 EGP']]],
    'payment of another entity' => [function () {
        $payment = ($this->pay)(egp('1'))->post();

        return [fn () => Books::open('OTHER')->payments()->void($payment), ['entity' => 'OTHER', 'payment' => $payment->id]];
    }],
    'void payment' => [function () {
        $payment = $this->books->payments()->void(($this->pay)(egp('1'))->post());

        return [fn () => $this->books->payments()->void($payment), ['payment' => $payment->id]];
    }],
    'key of another payment' => [function () {
        $payment = ($this->pay)(egp('1'))->idempotencyKey('k')->post();

        return [fn () => ($this->pay)(egp('2'))->idempotencyKey('k')->post(), ['key' => 'k', 'payment' => $payment->id]];
    }],
    'more than open' => [fn () => [fn () => ($this->pay)(egp('20'))->against(($this->sell)()->issue(), egp('11'))->post(), ['open' => '10.00 EGP', 'given' => '11.00 EGP']]],
    'more than paid' => [fn () => [fn () => ($this->pay)(egp('5'))->against(($this->sell)()->issue(), egp('6'))->post(), ['left' => '5.00 EGP', 'given' => '6.00 EGP']]],
    'item twice' => [function () {
        $item = $this->books->openItems()->behind(($this->sell)()->issue())[0];

        return [fn () => ($this->pay)(egp('5'))->against($item, egp('1'))->against($item, egp('1'))->post(), ['item' => $item->id]];
    }],
    'item of another party' => [function () {
        $item = $this->books->openItems()->behind(($this->sell)()->issue())[0];
        $mona = Customer::query()->create(['name' => 'Mona']);

        return [fn () => $this->books->payments()->receive($mona, egp('5'))->on('2027-01-10')->through('main_cash')->against($item)->post(), ['item' => $item->id]];
    }],
    'items of two currencies' => [function () {
        $entry = $this->books->journal()->on('2027-01-10')->allowControlAccounts()
            ->debit('accounts_receivable', egp('1'), $this->ali)->debit('accounts_receivable', usd('1'), $this->ali, rate: '48')->credit('sales_revenue', egp('49'))->post();

        return [fn () => ($this->pay)(egp('5'))->against($entry)->post(), ['item' => $this->books->openItems()->behind($entry)[1]->id]];
    }],
    'nothing open' => [fn () => [fn () => ($this->pay)(egp('5'))->against($this->ali)->post(), ['target' => Customer::class, 'key' => (string) $this->ali->id]]],

    'tax without a rate' => [fn () => [fn () => $this->books->taxes()->rateOn('VAT', '2026-12-31'), ['tax' => 'VAT', 'date' => '2026-12-31']]],
    'tax twice on a line' => [fn () => [fn () => $this->books->documents()->invoice($this->ali)->on('2027-01-10')->line('A', '1', taxes: ['VAT', 'VAT'])->issue(), ['tax' => 'VAT']]],
    'not a withholding tax' => [fn () => [fn () => $this->books->taxes()->withheld('VAT', egp('1'), '2027-01-10'), ['tax' => 'VAT']]],
    'unknown tax' => [fn () => [fn () => $this->books->taxes()->resolve('X'), ['entity' => 'ACME', 'tax' => 'X']]],
    'tax code' => [fn () => [fn () => $this->books->taxes()->create('a b', 'X', '1', '2027-01-01'), ['tax' => 'a b']]],
    'tax that exists' => [fn () => [fn () => $this->books->taxes()->create('VAT', 'X', '1', '2027-01-01'), ['tax' => 'VAT']]],
    'percentage as text' => [fn () => [fn () => $this->books->taxes()->setRate('VAT', 'x', '2027-01-01'), ['percent' => 'x']]],
    'percentage out of range' => [fn () => [fn () => $this->books->taxes()->setRate('VAT', '1001', '2027-01-01'), ['percent' => '1001']]],
    'tax report backwards' => [fn () => [fn () => $this->books->taxReport('2027-02-01', '2027-01-01'), ['from' => '2027-02-01', 'to' => '2027-01-01']]],

    'reversal of a settlement entry' => [function () {
        $invoice = $this->books->openItems()->behind(($this->sell)()->issue())[0];
        $advance = $this->books->openItems()->behind(($this->pay)(egp('10'))->post())[0];
        $entry = $this->books->openItems()->settle($invoice, $advance)[0]->transferEntry;

        return [fn () => $this->books->reverse($entry), ['entry' => $entry->id]];
    }],
    'section key' => [function () {
        config(['accounting.reports.income_statement' => [['key' => 'other_revenue', 'name' => ['en' => 'X']]]]);

        return [fn () => $this->books->incomeStatement(null, '2027-01-31'), ['section' => 'other_revenue']];
    }],
    'account in two sections' => [function () {
        config(['accounting.reports.income_statement' => [['key' => 'a', 'name' => ['en' => 'A'], 'accounts' => ['4101']], ['key' => 'b', 'name' => ['en' => 'B'], 'accounts' => ['4101']]]]);

        return [fn () => $this->books->incomeStatement(null, '2027-01-31'), ['account' => '4101']];
    }],
    'asset in a section' => [function () {
        config(['accounting.reports.income_statement' => [['key' => 'a', 'name' => ['en' => 'A'], 'accounts' => ['1101']]]]);

        return [fn () => $this->books->incomeStatement(null, '2027-01-31'), ['account' => '1101']];
    }],
]);

it('tells which part of the ledger went wrong', function (Closure $case) {
    $this->dimensions = $this->books->dimensions();
    $this->dimensions->create('branch', 'Branch');
    $this->dimensions->addValue('branch', 'ALL', 'All', group: true);
    $this->dimensions->addValue('branch', 'CAI', 'Cairo', parent: 'ALL');
    $this->spend = fn (array $dimensions = []) => $this->books->journal()->on('2027-01-15')->debit('rent_expense', egp('1'), dimensions: $dimensions)->credit('main_cash', egp('1'));
    [$act, $message, $context] = $case->bindTo($this)();

    expect(failure($act))->toBe([$message, $context]);
})->with([
    'dimension twice' => [fn () => [fn () => $this->dimensions->create('branch', 'X'), 'Dimension [branch] already exists.', ['dimension' => 'branch']]],
    'dimension code' => [fn () => [fn () => $this->dimensions->create('B', 'X'), '[B] is not a valid dimension code.', ['code' => 'B']]],
    'dimension unknown' => [fn () => [fn () => $this->dimensions->resolve('x'), 'Entity [ACME] has no dimension [x].', ['entity' => 'ACME', 'dimension' => 'x']]],
    'dimension of another entity' => [fn () => [fn () => Books::open('OTHER')->dimensions()->resolve($this->dimensions->find('branch')), 'Dimension [branch] does not belong to entity [OTHER].', ['entity' => 'OTHER', 'dimension' => 'branch']]],
    'value attributes' => [fn () => [fn () => $this->dimensions->updateValue('branch', 'CAI', ['colour' => 'red', 'id' => 5]), 'These attributes of a dimension value cannot be edited: colour, id.', []]],
    'value unknown' => [fn () => [fn () => $this->dimensions->value('branch', 'X'), 'Dimension [branch] has no value [X].', ['dimension' => 'branch', 'value' => 'X']]],
    'value of another dimension' => [function () {
        $this->dimensions->create('project', 'Project');

        return [fn () => $this->dimensions->value('project', $this->dimensions->value('branch', 'CAI')), 'Dimension [project] has no value [CAI].', ['dimension' => 'project', 'value' => 'CAI']];
    }],
    'value twice' => [fn () => [fn () => $this->dimensions->addValue('branch', 'CAI', 'X'), 'Dimension [branch] already has a value [CAI].', ['dimension' => 'branch', 'value' => 'CAI']]],
    'value below a leaf' => [fn () => [fn () => $this->dimensions->addValue('branch', 'X', 'X', parent: 'CAI'), '[X] cannot be placed there: its parent is not a group.', ['value' => 'X']]],
    'value that is a parent' => [fn () => [fn () => $this->dimensions->updateValue('branch', 'ALL', ['is_group' => false]), '[ALL] is in use, so it cannot change between a group and a value.', ['value' => 'ALL']]],
    'value in use' => [fn () => [fn () => $this->dimensions->deleteValue('branch', 'ALL'), '[ALL] is in use and cannot be deleted. Deactivate it instead.', ['value' => 'ALL']]],
    'value deleted' => [function () {
        $value = $this->dimensions->value('branch', 'CAI');
        $this->dimensions->deleteValue('branch', 'CAI');

        return [fn () => $this->dimensions->deleteValue('branch', $value), 'Dimension value [CAI] no longer exists.', ['value' => 'CAI']];
    }],
    'line without values' => [fn () => [fn () => ($this->spend)(['branch' => []])->post(), 'Dimension [branch] needs at least one value.', ['dimension' => 'branch']]],
    'line on a group' => [fn () => [fn () => ($this->spend)(['branch' => 'ALL'])->post(), 'Dimension value [ALL] is a group and cannot be posted to.', ['value' => 'ALL']]],
    'line without a required dimension' => [function () {
        $this->dimensions->require('5210', 'branch');

        return [fn () => ($this->spend)()->post(), 'Account [5210] needs a [branch] on every line.', ['account' => '5210', 'dimension' => 'branch']];
    }],
    'dimension on a group account' => [fn () => [fn () => $this->dimensions->require('5200', 'branch'), 'Group account [5200] has no lines to analyse.', ['account' => '5200']]],

    'role on a group account' => [fn () => [fn () => $this->books->roles()->assign('main_cash', '1100'), 'Group account [1100] cannot take a role.', ['account' => '1100', 'role' => 'main_cash']]],
    'role that is ambiguous' => [function () {
        $this->books->roles()->override('sales_revenue', '4102', ['a' => '1']);
        $this->books->roles()->override('sales_revenue', '4101', ['b' => '1']);

        return [fn () => $this->books->roles()->resolve('sales_revenue', ['a' => '1', 'b' => '1']), 'Several accounts match the role [sales_revenue] equally well: 4102, 4101. Add an override that names all the conditions.', ['entity' => 'ACME', 'role' => 'sales_revenue']];
    }],
    'chart unknown' => [fn () => [fn () => $this->books->applyChart('nope'), 'Unknown chart template [nope]. Available: '.implode(', ', ChartTemplates::names()).'.', ['template' => 'nope']]],
    'base currency of a used entity' => [function () {
        ($this->entry)()->post();

        return [fn () => $this->books->entity->update(['base_currency' => 'USD']), 'Entity [ACME] already has entries, so its base currency cannot change.', ['entity' => 'ACME']];
    }],
    'period that cannot move' => [fn () => [fn () => $this->books->periods()->reopen($this->books->periods()->on('2027-01-01'), 'Why'), 'Period [2027/1] cannot go from open to open this way.', ['period' => '2027/1', 'from' => 'open', 'to' => 'open']]],
    'period closed' => [function () {
        $this->books->periods()->close($this->books->periods()->on('2027-01-15'));

        return [fn () => ($this->entry)()->post(), 'Period [2027/1] is closed and does not accept this entry.', ['period' => '2027/1', 'status' => 'closed']];
    }],

    'rate to another currency' => [fn () => [fn () => $this->books->journal()->on('2027-01-15')->debit('main_cash', usd('1'), rate: ExchangeRate::of('USD', 'EUR', '1', '2027-01-15'))->credit('capital', egp('1'))->post(), 'The rate converts to EUR, but the base currency is EGP.', ['expected' => 'EGP', 'actual' => 'EUR']]],
    'base in another currency' => [fn () => [fn () => $this->books->journal()->on('2027-01-15')->debit('main_cash', usd('1'), base: usd('1'))->credit('capital', egp('1'))->post(), 'The base amount is in USD, but the base currency is EGP.', ['expected' => 'EGP', 'actual' => 'USD']]],
    'party not saved' => [fn () => [fn () => $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('1'), party: new Customer)->credit('capital', egp('1'))->post(), 'The party of an entry must be saved first.', ['model' => Customer::class]]],
    'currency of an account' => [function () {
        $this->books->accounts()->create('9', 'Dollars', AccountType::Asset, currency: 'USD');

        return [fn () => $this->books->journal()->on('2027-01-15')->debit($this->books->account('9'), egp('1'))->credit('capital', egp('1'))->post(), 'Account [9] only accepts USD, not EGP.', ['account' => '9', 'expected' => 'USD', 'actual' => 'EGP']];
    }],
    'key of a draft' => [function () {
        $draft = ($this->entry)()->idempotencyKey('k')->saveDraft();

        return [fn () => ($this->entry)()->idempotencyKey('k')->post(), 'The idempotency key [k] belongs to a draft. Post that draft instead.', ['key' => 'k', 'entry' => $draft->id]];
    }],
    'draft posted twice' => [function () {
        $draft = ($this->entry)()->saveDraft();
        $stale = $draft->replicate()->setRawAttributes($draft->getAttributes(), true);
        $stale->exists = true;
        $this->books->ledger()->postDraft($draft);

        return [fn () => $this->books->ledger()->deleteDraft($stale), 'The entry is not a draft any more.', ['entry' => $draft->id, 'status' => 'posted']];
    }],
    'reversed twice' => [function () {
        $entry = ($this->entry)()->post();
        $this->books->reverse($entry);

        return [fn () => $this->books->reverse($entry), 'Entry [GEN-2027-000001] is already reversed.', ['entry' => $entry->id]];
    }],
    'reversal of a draft' => [function () {
        $draft = ($this->entry)()->saveDraft();

        return [fn () => $this->books->reverse($draft), 'The entry cannot be reversed: it is not posted.', ['entry' => $draft->id]];
    }],
    'entry of another entity' => [function () {
        $entry = ($this->entry)()->post();

        return [fn () => Books::open('OTHER')->reverse($entry), 'The entry does not belong to entity [OTHER].', ['entity' => 'OTHER', 'entry' => $entry->id]];
    }],
]);

it('explains what is wrong with money that moves', function (Closure $act, string $message, array $context = []) {
    $money = $this->books->moneyAccounts();
    [$this->cash, $this->bank] = [$money->openCash('main_cash'), $money->openBank('main_bank')];
    $this->ali = Customer::query()->create(['name' => 'Ali']);
    ($this->entry)('2027-01-01')->post();
    $this->cheque = $this->books->cheques()->receive($this->ali, egp('1'))->number('77')->on('2027-01-10')->post();
    $this->custody = $this->books->custodies()->give($this->ali, egp('2'))->from('main_cash')->on('2027-01-10')->post();
    $this->transfer = $this->books->transfers()->send(egp('1'))->from('main_cash')->to('main_bank')->on('2027-01-10')->inTransit()->post();
    $this->statement = $this->books->bankReconciliation()->import('main_bank', '2027-01-01', '2027-01-31', egp('0'), egp('5'), [new StatementRow('2027-01-05', egp('5'))]);

    [$actual, $actualContext] = failure($act->bindTo($this));
    $context = array_map(fn (mixed $value) => $value instanceof Closure ? $value->bindTo($this)() : $value, $context);
    expect($actual)->toBe($message)->and($actualContext)->toBe($context);
})->with([
    'not a money account' => [fn () => $this->books->moneyAccounts()->get('petty_cash'), 'Account [1102] is not a cash box or a bank account. Open it as one first.', ['entity' => 'ACME', 'account' => '1102']],
    'opened twice' => [fn () => $this->books->moneyAccounts()->openBank('main_bank'), 'Account [1110] cannot be a cash box or a bank account: it already is one.', ['account' => '1110']],
    'money account in use' => [fn () => $this->books->moneyAccounts()->remove('main_bank'), 'Account [1110] has transfers, cheques, custodies or statements.', ['account' => '1110']],
    'money account of another entity' => [fn () => Books::open('OTHER')->moneyAccounts()->get($this->bank), 'The cash or bank account does not belong to entity [OTHER].', ['entity' => 'OTHER', 'money_account' => fn () => $this->bank->id]],
    'overdraft' => [fn () => $this->books->moneyAccounts()->limitOverdraft('main_bank', usd('5')), 'An overdraft limit must be in EGP and not negative, [5.00 USD] given.', ['currency' => 'EGP']],
    'currency of a new money account' => [fn () => $this->books->moneyAccounts()->openBank('capital', 'USD'), 'Account [3101] cannot be a cash box or a bank account: it is not an asset or a liability.', ['account' => '3101']],
    'account in use as a cash box' => [fn () => [$this->books->moneyAccounts()->openCash('petty_cash'), $this->books->accounts()->update('1102', ['is_control' => true])], 'Account [1102] is a cash box or a bank account.', ['account' => '1102']],
    'no cash' => [fn () => $this->books->journal()->on('2027-01-10')->debit('rent_expense', egp('3'))->credit('main_cash', egp('3'))->post(), 'Account [1101] would hold -1.00 EGP on 2027-01-10.', ['account' => '1101', 'balance' => '-1.00 EGP', 'day' => '2027-01-10', 'overdraft' => '0.00 EGP']],
    'dollars in a pound account' => [fn () => $this->books->journal()->on('2027-01-10')->debit('main_bank', usd('1'), rate: '50')->credit('capital', usd('1'), rate: '50')->post(), 'Account [1110] only holds EGP, not USD.', ['account' => '1110', 'expected' => 'EGP', 'actual' => 'USD']],
    'reversed behind its back' => [fn () => $this->books->reverse($this->transfer->entry), 'Entry [GEN-2027-000004] belongs to [TRF-2027-000001], which still stands. Take that back instead.', ['entry' => fn () => $this->transfer->entry_id, 'owner' => 'TRF-2027-000001']],

    'transfer of nothing' => [fn () => $this->books->transfers()->send(egp('0'))->from('main_cash')->to('main_bank')->on('2027-01-10')->post(), 'Every amount of a transfer must be above zero, [0.00 EGP] given.'],
    'transfer to itself' => [fn () => $this->books->transfers()->send(egp('1'))->from('main_cash')->to('main_cash')->on('2027-01-10')->post(), 'The transfer cannot be made: both accounts are the same.'],
    'transfer in another currency' => [fn () => $this->books->transfers()->send(usd('1'))->from('main_cash')->to('main_bank')->on('2027-01-10')->post(), 'What is sent must be in EGP, not USD.', ['expected' => 'EGP', 'actual' => 'USD']],
    'arrival too early' => [fn () => $this->books->transfers()->arrive($this->transfer, '2027-01-09'), 'Transfer [TRF-2027-000001] was still moving on 2027-01-10.', ['transfer' => fn () => $this->transfer->id, 'date' => '2027-01-09']],
    'arrival of too much' => [fn () => $this->books->transfers()->arrive($this->transfer, '2027-01-10', egp('2')), 'More arrived than was sent: 2.00 EGP of 1.00 EGP.', ['sent' => '1.00 EGP', 'received' => '2.00 EGP']],
    'arrival of nothing' => [fn () => $this->books->transfers()->arrive($this->transfer, '2027-01-10', egp('0')), 'What arrived must be above zero and in EGP, [0.00 EGP] given.', ['currency' => 'EGP']],
    'transfer voided twice' => [fn () => [$this->books->transfers()->void($this->transfer), $this->books->transfers()->void($this->transfer)], 'Transfer [TRF-2027-000001] is void.', ['transfer' => fn () => $this->transfer->id]],
    'transfer of another entity' => [fn () => Books::open('OTHER')->transfers()->void($this->transfer), 'The transfer does not belong to entity [OTHER].', ['entity' => 'OTHER', 'transfer' => fn () => $this->transfer->id]],
    'rate for the base currency' => [fn () => $this->books->transfers()->send(egp('1'))->from('main_cash')->to('main_bank')->on('2027-01-10')->rate('2')->post(), 'The transfer cannot be made: nothing is exchanged, so there is no rate.'],

    'cheque entered twice' => [fn () => $this->books->cheques()->receive($this->ali, egp('1'))->number('77')->on('2027-01-10')->post(), 'Cheque [77] was already entered.', ['cheque' => fn () => $this->cheque->id]],
    'cheque step out of order' => [fn () => $this->books->cheques()->clear($this->cheque, '2027-01-10'), 'Cheque [77] is received, so that cannot be done with it.', ['cheque' => fn () => $this->cheque->id, 'status' => 'received']],
    'cheque step too early' => [fn () => $this->books->cheques()->giveBack($this->cheque, '2027-01-09'), 'Cheque [77] became received on 2027-01-10, after 2027-01-09.', ['cheque' => fn () => $this->cheque->id, 'date' => '2027-01-09']],
    'cheque deposited in a cash box' => [fn () => $this->books->cheques()->deposit($this->cheque, 'main_cash', '2027-01-10'), 'Cheque [77] can only be deposited in a bank account.', ['cheque' => fn () => $this->cheque->id]],
    'cheque collected nowhere' => [fn () => $this->books->cheques()->collect($this->cheque, '2027-01-10'), 'Cheque [77] was not deposited, so say which account it is about.', ['cheque' => fn () => $this->cheque->id]],
    'cheque with a charge of nothing' => [fn () => $this->books->cheques()->collect($this->cheque, '2027-01-10', 'main_bank', egp('0')), 'The bank charge must be above zero and in EGP, [0.00 EGP] given.', ['cheque' => fn () => $this->cheque->id]],
    'cheque on a cash box' => [fn () => $this->books->cheques()->issue($this->ali, egp('1'))->number('1')->from('main_cash')->on('2027-01-10')->post(), 'A cheque can only be drawn on a bank account.', ['account' => '1101']],
    'cheque in another currency' => [fn () => $this->books->cheques()->issue($this->ali, usd('1'))->rate('50')->number('1')->from('main_bank')->on('2027-01-10')->post(), 'The account of the cheque holds EGP, not USD.', ['expected' => 'EGP', 'actual' => 'USD']],
    'cheque of another entity' => [fn () => Books::open('OTHER')->cheques()->giveBack($this->cheque, '2027-01-10'), 'The cheque does not belong to entity [OTHER].', ['entity' => 'OTHER', 'cheque' => fn () => $this->cheque->id]],
    'payment of a cheque voided' => [fn () => $this->books->payments()->void($this->cheque->payment), 'Payment [RCT-2027-000001] was made by cheque [77]. Say what became of the cheque instead.', ['payment' => fn () => $this->cheque->payment_id, 'cheque' => fn () => $this->cheque->id]],
    'key of a payment used for a cheque' => [function () {
        $this->books->payments()->receive($this->ali, egp('1'))->reference('5')->through('notes_receivable')->on('2027-01-10')->idempotencyKey('k')->post();
        $this->books->cheques()->receive($this->ali, egp('1'))->number('5')->on('2027-01-10')->idempotencyKey('k')->post();
    }, 'The idempotency key was already used for something else than this cheque.', ['payment' => fn () => $this->cheque->payment_id + 1]],

    'custody with settlements' => [function () {
        $this->books->custodies()->settle($this->custody)->on('2027-01-10')->returning(egp('1'))->post();
        $this->books->custodies()->void($this->custody);
    }, 'Custody [CST-2027-000001] has settlements. Void them first.', ['custody' => fn () => $this->custody->id]],
    'custody voided twice' => [fn () => [$this->books->custodies()->void($this->custody), $this->books->custodies()->void($this->custody)], 'Custody [CST-2027-000001] is void.', ['custody' => fn () => $this->custody->id]],
    'settlement voided twice' => [function () {
        $this->settlement = $this->books->custodies()->settle($this->custody)->on('2027-01-10')->returning(egp('1'))->post();
        $this->books->custodies()->voidSettlement($this->settlement);
        $this->books->custodies()->voidSettlement($this->settlement);
    }, 'Settlement [CSS-2027-000001] is already void.', ['settlement' => fn () => $this->settlement->id]],
    'custody in another currency' => [fn () => $this->books->custodies()->give($this->ali, usd('1'))->from('main_cash')->on('2027-01-10')->post(), 'Account [1101] holds EGP, not USD.', ['expected' => 'EGP', 'actual' => 'USD']],
    'custody of another entity' => [fn () => Books::open('OTHER')->custodies()->outstanding($this->custody), 'The custody does not belong to entity [OTHER].', ['entity' => 'OTHER', 'custody' => fn () => $this->custody->id]],

    'statement of a cash box' => [fn () => $this->books->bankReconciliation()->import('main_cash', '2027-01-01', '2027-01-31', egp('0'), egp('0'), []), 'Account [1101] is a cash box, which has no statements.', ['account' => '1101']],
    'statement that ends before it starts' => [fn () => $this->books->bankReconciliation()->import('main_bank', '2027-02-02', '2027-02-01', egp('5'), egp('5'), []), 'The statement ends before it starts.'],
    'statement in another currency' => [fn () => $this->books->bankReconciliation()->import('main_bank', '2027-02-01', '2027-02-28', usd('5'), egp('5'), []), 'The statement must be in EGP, not USD.', ['expected' => 'EGP', 'actual' => 'USD']],
    'statement line of nothing' => [fn () => $this->books->bankReconciliation()->import('main_bank', '2027-02-01', '2027-02-28', egp('5'), egp('5'), [new StatementRow('2027-02-01', egp('0'))]), 'Line 1 of the statement has no amount, or a date outside its days.', ['line' => 1]],
    'statement that does not add up' => [fn () => $this->books->bankReconciliation()->import('main_bank', '2027-02-01', '2027-02-28', egp('5'), egp('6'), []), 'The lines lead to 5.00 EGP, but the statement closes with 6.00 EGP.', ['sum' => '5.00 EGP', 'closing' => '6.00 EGP']],
    'statement of days it already has' => [fn () => $this->books->bankReconciliation()->import('main_bank', '2027-01-31', '2027-02-28', egp('5'), egp('5'), []), 'The last statement of account [1110] already goes to 2027-01-31.', ['statement' => fn () => $this->statement->id]],
    'statement with a gap' => [fn () => $this->books->bankReconciliation()->import('main_bank', '2027-02-01', '2027-02-28', egp('6'), egp('6'), []), 'The statement opens with 6.00 EGP, but the one before it closed with 5.00 EGP.', ['statement' => fn () => $this->statement->id, 'opening' => '6.00 EGP', 'closing' => '5.00 EGP']],
    'statement not reconciled' => [fn () => $this->books->bankReconciliation()->complete($this->statement), 'The statement is not reconciled: 1 of its lines are not matched, and 0.00 EGP is not explained.', ['statement' => fn () => $this->statement->id, 'unmatched' => 1, 'difference' => '0.00 EGP']],
    'statement not complete' => [fn () => $this->books->bankReconciliation()->reopen($this->statement), 'The statement is not complete.', ['statement' => fn () => $this->statement->id]],
    'statement of another entity' => [fn () => Books::open('OTHER')->bankReconciliation()->report($this->statement), 'The statement does not belong to entity [OTHER].', ['entity' => 'OTHER', 'statement' => fn () => $this->statement->id]],
    'match of different amounts' => [fn () => $this->books->bankReconciliation()->match($this->statement, $this->statement->lines()->sole(), []), 'The bank has 5.00 EGP and the books have 0.00 EGP.', ['bank' => '5.00 EGP', 'books' => '0.00 EGP']],
    'match of an entry elsewhere' => [fn () => $this->books->bankReconciliation()->match($this->statement, [], $this->custody->entry), 'An entry is not on this account, or is already matched.', ['key' => fn () => $this->custody->entry_id]],
]);

it('explains what is wrong with closing', function (Closure $act, string $message, array $context = []) {
    $this->year = FiscalYear::query()->sole();
    $this->next = $this->books->periods()->createYear('2028-01-01');
    ($this->entry)()->post();
    $this->rent = $this->books->recurring()->create('Rent', ($this->entry)('2027-01-31'), times: 1);

    [$actual, $actualContext] = failure($act->bindTo($this));
    $context = array_map(fn (mixed $value) => $value instanceof Closure ? $value->bindTo($this)() : $value, $context);
    expect($actual)->toBe($message)->and($actualContext)->toBe($context);
})->with([
    'rate of the base currency' => [fn () => $this->books->revaluation()->preview('2027-01-31', ['EGP' => '1']), 'Money in the base currency EGP needs no rate.', ['currency' => 'EGP']],

    'year closed twice' => [fn () => [$this->books->yearEnd()->close($this->year), $this->books->yearEnd()->close($this->year)], 'Fiscal year [2027] is already closed.', ['year' => '2027']],
    'year closed too early' => [fn () => $this->books->yearEnd()->close($this->next), 'Close fiscal year [2027] before [2028].', ['year' => '2028', 'earlier' => '2027']],
    'year that is open' => [fn () => $this->books->yearEnd()->reopen($this->year, 'x'), 'Fiscal year [2027] is not closed.', ['year' => '2027']],
    'year reopened too early' => [function () {
        $this->books->yearEnd()->close($this->year);
        $this->books->yearEnd()->close($this->next);
        $this->books->yearEnd()->reopen($this->year, 'x');
    }, 'Reopen fiscal year [2028] before [2027].', ['year' => '2027', 'later' => '2028']],
    'period that never opened' => [function () {
        setPeriodStatus($this->books->periods()->on('2027-06-01'), 'future');
        $this->books->yearEnd()->close($this->year);
    }, 'Period [2027/6] has not been opened yet.', ['year' => '2027', 'period' => '2027/6']],
    'profit that would go nowhere' => [function () {
        $this->books->journal()->on('2027-01-15')->debit('main_cash', egp('5'))->credit('sales_revenue', egp('5'))->post();
        $this->books->roles()->assign('retained_earnings', '4201');
        $this->books->yearEnd()->close($this->year);
    }, 'Profit goes to an equity account, but the role [retained_earnings] leads to [4201].', ['account' => '4201']],
    'year of another entity' => [fn () => Books::open('OTHER')->yearEnd()->close($this->year), 'The fiscal year does not belong to entity [OTHER].', ['entity' => 'OTHER', 'year' => fn () => $this->year->id]],

    'recurring entry twice' => [fn () => $this->books->recurring()->create('Rent', ($this->entry)()), 'There already is a recurring entry [Rent].', ['name' => 'Rent']],
    'recurring entry without a name' => [fn () => $this->books->recurring()->create('', ($this->entry)()), 'The recurring entry [] cannot be saved: its name must have 1 to 191 characters.', ['name' => '']],
    'recurring entry that is adjusting' => [fn () => $this->books->recurring()->create('B', ($this->entry)()->adjusting()), 'The entry cannot come back: it only posts to open, ordinary periods.'],
    'recurring entry on a group' => [fn () => $this->books->recurring()->create('B', $this->books->journal()->on('2027-01-15')->debit($this->books->account('1100'), egp('5'))->credit('capital', egp('5'))), 'The entry cannot come back: [1100] is a group account.', ['account' => '1100']],
    'recurring entry of an unsaved party' => [fn () => $this->books->recurring()->create('B', $this->books->journal()->on('2027-01-15')->debit('accounts_receivable', egp('5'), new Customer)->credit('capital', egp('5'))), 'The entry cannot come back: save its party first.'],
    'recurring entry finished' => [fn () => [$this->books->recurring()->skip($this->rent), $this->books->recurring()->skip($this->rent)], 'The recurring entry [Rent] is finished.', ['name' => 'Rent']],
    'recurring entry of another entity' => [fn () => Books::open('OTHER')->recurring()->pause($this->rent), 'The recurring entry does not belong to entity [OTHER].', ['entity' => 'OTHER', 'recurring_entry' => fn () => $this->rent->id]],
]);

it('explains what is wrong with plans and approvals', function (Closure $act, string $message, array $context = []) {
    foreach (['allocations', 'approvals'] as $feature) {
        $this->books->features()->enable($feature);
    }

    $this->books->dimensions()->create('cost_center', 'Cost center');
    $this->books->dimensions()->addValue('cost_center', 'A', 'A');
    $this->books->dimensions()->addValue('cost_center', 'ALL', 'All', group: true);
    $this->year = FiscalYear::query()->sole();
    $this->defer = fn (string $name, string $to = '2027-02-28') => $this->books->deferrals()->create($name, DeferralKind::PrepaidExpense, 'rent_expense', egp('10'), '2027-01-01', $to);
    $this->share = fn (string $name, array $accounts = ['5200'], array $to = ['A' => 1]) => $this->books->allocations()->create($name, $accounts, 'cost_center', null, $to);

    [$actual, $actualContext] = failure($act->bindTo($this));
    $context = array_map(fn (mixed $value) => $value instanceof Closure ? $value->bindTo($this)() : $value, $context);
    expect($actual)->toBe($message)->and($actualContext)->toBe($context);
})->with([
    'deferral of half months' => [fn () => ($this->defer)('X', '2027-02-10'), 'The deferral [X] cannot be saved: it does not cover whole months. Spread it by days.', ['name' => 'X']],
    'deferral twice' => [fn () => [($this->defer)('X'), ($this->defer)('X')], 'There already is a deferral [X].', ['name' => 'X']],
    'deferral on a group' => [fn () => $this->books->deferrals()->create('X', DeferralKind::PrepaidExpense, $this->books->account('5200'), egp('1'), '2027-01-01', '2027-01-31'), 'Account [5200] is a group or a control account, which a deferral cannot use.', ['account' => '5200']],
    'deferral of another entity' => [fn () => Books::open('OTHER')->deferrals()->stop($this->x = ($this->defer)('X')), 'The deferral does not belong to entity [OTHER].', ['entity' => 'OTHER', 'deferral' => fn () => $this->x->id]],
    'deferral that is waiting' => [function () {
        $this->books->deferrals()->finish($x = ($this->defer)('X'), '2027-01-31');
        $this->books->deferrals()->finish($x, '2027-01-31');
    }, 'The deferral [X] cannot be finished: a draft of it is still waiting. Post or delete that first.', ['name' => 'X']],

    'allocation twice' => [fn () => [($this->share)('X'), ($this->share)('X')], 'There already is an allocation [X].', ['name' => 'X']],
    'allocation of cash' => [fn () => ($this->share)('X', ['1101']), 'The allocation [X] is about costs and revenue, which [1101] is not.', ['name' => 'X', 'account' => '1101']],
    'allocation to a group' => [fn () => ($this->share)('X', to: ['ALL' => 1]), 'The allocation [X] cannot go to [ALL], which is a group.', ['name' => 'X', 'value' => 'ALL']],
    'allocation of another entity' => [fn () => Books::open('OTHER')->allocations()->preview($this->x = ($this->share)('X'), '2027-01-01', '2027-01-31'), 'The allocation does not belong to entity [OTHER].', ['entity' => 'OTHER', 'allocation' => fn () => $this->x->id]],
    'allocation backwards' => [fn () => $this->books->allocations()->preview(($this->share)('X'), '2027-02-01', '2027-01-31'), 'An allocation cannot start after it ends.', ['from' => '2027-02-01', 'to' => '2027-01-31']],

    'entry without approval' => [fn () => ($this->entry)()->post(), 'An entry of 5.00 EGP needs approval. Save it as a draft and submit it.', ['total' => '5.00 EGP']],
    'approval by nobody' => [fn () => $this->books->approvals()->approve($this->x = $this->books->approvals()->post(($this->entry)())), 'This entry of 5.00 EGP cannot be decided on: nobody is signed in.', ['entry' => fn () => $this->x->id, 'actor' => null]],
    'approval of a draft' => [fn () => $this->books->approvals()->approve($this->x = ($this->entry)()->saveDraft()), 'The entry is not waiting for approval.', ['entry' => fn () => $this->x->id, 'status' => 'draft']],
    'submitted twice' => [fn () => $this->books->approvals()->submit($this->x = $this->books->approvals()->post(($this->entry)())), 'The entry is not a draft any more.', ['entry' => fn () => $this->x->id, 'status' => 'pending']],
    'approval of another entity' => [fn () => Books::open('OTHER')->approvals()->reject($this->x = ($this->entry)()->saveDraft(), 'y'), 'The entry does not belong to entity [OTHER].', ['entity' => 'OTHER', 'entry' => fn () => $this->x->id]],
    'approval limit' => [fn () => $this->books->approvals()->allow('x', usd('5')), 'A limit must be in EGP and not negative, [5.00 USD] given.', ['amount' => '5.00 USD']],

    'budget twice' => [fn () => [$this->books->budgets()->create($this->year, 'X'), $this->books->budgets()->create($this->year, 'X')], 'Fiscal year [2027] already has a budget [X].', ['name' => 'X', 'year' => '2027']],
    'budget of another year' => [fn () => Books::open('OTHER')->budgets()->create($this->year, 'X'), 'The fiscal year does not belong to entity [OTHER].', ['entity' => 'OTHER', 'year' => fn () => $this->year->id]],
    'budget of another entity' => [fn () => Books::open('OTHER')->budgets()->delete($this->x = $this->books->budgets()->create($this->year, 'X')), 'The budget does not belong to entity [OTHER].', ['entity' => 'OTHER', 'budget' => fn () => $this->x->id]],
    'budget of dollars' => [fn () => $this->books->budgets()->set($this->books->budgets()->create($this->year, 'X'), '5210', usd('12')), 'A budget must be in EGP and not negative, [1.00 USD] given.', ['account' => '5210']],
    'budget compared elsewhere' => [fn () => $this->books->budgets()->compare($this->books->budgets()->create($this->year, 'X'), '2028-01-01', '2028-01-31'), 'Fiscal year [2027] has no period between 2028-01-01 and 2028-01-31.', ['from' => '2028-01-01', 'to' => '2028-01-31']],
    'budget exceeded' => [function () {
        $this->books->features()->disable('approvals');
        $this->books->budgets()->set($this->books->budgets()->create($this->year, 'X', BudgetControl::Block), '5210', egp('12'), ['cost_center', 'A']);
        $this->books->journal()->on('2027-01-15')->debit('rent_expense', egp('5'), dimensions: ['cost_center' => 'A'])->credit('main_cash', egp('5'))->post();
    }, '[5210] of [A] would reach 5.00 EGP by 2027-01-31, but the budget [X] only has 1.00 EGP.', ['budget' => 'X', 'account' => '5210', 'value' => 'A', 'until' => '2027-01-31', 'planned' => '1.00 EGP', 'actual' => '5.00 EGP']],

    'account that is planned with' => [fn () => [($this->share)('X', ['5210']), $this->books->accounts()->delete('5210')], 'Account [5210] is part of a budget, a deferral, an allocation, an asset or a loan.', ['account' => '5210']],
    'center that is planned with' => [fn () => [($this->share)('X'), $this->books->dimensions()->deleteValue('cost_center', 'A')], '[A] is part of a budget or an allocation.', ['value' => 'A']],
]);

it('explains what is wrong with assets, loans and groups', function (Closure $act, string $message, array $context = []) {
    foreach (['loans', 'consolidation'] as $feature) {
        $this->books->features()->enable($feature);
    }

    $this->books->moneyAccounts()->openCash('main_cash');
    $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('100'))->credit('capital', egp('100'))->post();
    $this->loom = fn () => $this->asset ??= $this->books->assets()->acquire('Loom', egp('12'))->on('2027-01-01')->straightLine(12)->payFrom('main_cash');
    $this->loan = fn () => $this->owed ??= $this->books->loans()->borrow('Bank', egp('12'), LoanTerms::equalPrincipal('12', 12))->on('2027-01-01')->through('main_cash');

    [$actual, $actualContext] = failure($act->bindTo($this));
    $context = array_map(fn (mixed $value) => $value instanceof Closure ? $value->bindTo($this)() : $value, $context);
    expect($actual)->toBe($message)->and($actualContext)->toBe($context);
})->with([
    'asset for nothing' => [fn () => $this->books->assets()->acquire('X', egp('0'))->on('2027-01-01')->straightLine(12)->payFrom('main_cash'), 'The asset [X] cannot be added: its cost must be above zero.', ['name' => 'X']],
    'asset on a group' => [fn () => $this->books->assets()->acquire('X', egp('1'))->on('2027-01-01')->straightLine(12)->accounts(expense: $this->books->account('5200'))->payFrom('main_cash'), 'Account [5200] is a group or a control account, which an asset cannot use.', ['account' => '5200']],
    'asset that made nothing' => [fn () => $this->books->assets()->produce(($this->loom)(), 1, '2027-01-31'), 'Asset [FA-000001] cannot be changed: it is not depreciated by units.', ['asset' => fn () => $this->asset->id]],
    'asset of another entity' => [fn () => Books::open('OTHER')->assets()->undo(($this->loom)()), 'The asset does not belong to entity [OTHER].', ['entity' => 'OTHER', 'asset' => fn () => $this->asset->id]],

    'loan without a plan' => [fn () => $this->books->loans()->borrow('X', egp('1'), LoanTerms::bullet('12', 0))->on('2027-01-01')->through('main_cash'), 'The loan cannot be planned: it needs 1 to 600 installments.'],
    'loan of nothing' => [fn () => $this->books->loans()->borrow('X', egp('0'), LoanTerms::bullet('12'))->on('2027-01-01')->through('main_cash'), 'The loan [X] cannot be opened: its amount must be above zero.', ['name' => 'X']],
    'loan twice' => [fn () => [($this->loan)(), $this->books->loans()->borrow('Bank', egp('1'), LoanTerms::bullet('12'))->on('2027-01-01')->through('main_cash')], 'There already is a loan [Bank].', ['name' => 'Bank']],
    'loan taken back twice' => [fn () => [$this->books->loans()->undo(($this->loan)()), $this->books->loans()->undo($this->owed)], 'Loan [LN-000001] cannot be changed: nothing is left to take back.', ['loan' => fn () => $this->owed->id]],
    'loan of another entity' => [fn () => Books::open('OTHER')->loans()->undo(($this->loan)()), 'The loan does not belong to entity [OTHER].', ['entity' => 'OTHER', 'loan' => fn () => $this->owed->id]],

    'group with nobody' => [fn () => $this->books->consolidation()->include('NOBODY', '2027-01-01'), 'There is no entity [NOBODY].', ['entity' => 'NOBODY']],
    'group of itself' => [fn () => $this->books->consolidation()->include('ACME', '2027-01-01'), 'Entity [ACME] cannot be in the group of [ACME]: it is the parent.', ['entity' => 'ACME', 'parent' => 'ACME']],
    'group report backwards' => [fn () => $this->books->consolidation()->report('2027-02-01', '2027-01-31'), 'A report cannot start after it ends.', ['from' => '2027-02-01', 'to' => '2027-01-31']],
    'forecast backwards' => [fn () => $this->books->liquidity()->forecast('2027-01-31', on: '2027-02-01'), 'A report cannot start after it ends.', ['from' => '2027-02-01', 'to' => '2027-01-31']],
    'forecast that never ends' => [fn () => $this->books->liquidity()->forecast('2029-01-31', Frequency::Daily, '2027-01-01'), 'A forecast has at most 400 periods. Make them longer.', ['from' => '2027-01-01', 'to' => '2029-01-31']],
    'unknown rule template' => [fn () => $this->books->rules()->apply('shop'), 'Unknown rule template [shop]. Available: factory, inventory, payroll.', ['template' => 'shop']],
]);
