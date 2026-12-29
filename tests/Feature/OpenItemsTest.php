<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Exceptions\AccountRoleNotMapped;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\EntityMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidSettlement;
use MohamedMoussaSoli\Accounting\Exceptions\ItemSettled;
use MohamedMoussaSoli\Accounting\Exceptions\OverSettlement;
use MohamedMoussaSoli\Accounting\Exceptions\PeriodClosed;
use MohamedMoussaSoli\Accounting\Exceptions\SettlementUndone;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Subledger\Models\OpenItem;
use MohamedMoussaSoli\Accounting\Subledger\Models\Settlement;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use MohamedMoussaSoli\Accounting\Tests\Support\Customer;
use MohamedMoussaSoli\Accounting\Tests\Support\Invoice;

beforeEach(function () {
    $this->books = Books::open();
    $this->items = $this->books->openItems();
    $this->ali = Customer::query()->create(['name' => 'Ali']);

    // A sale raises what Ali owes, a credit lowers it.
    $this->sale = fn ($amount, string $rate = '48', string $on = '2027-01-10', ?Customer $party = null) => lastItem($this->books->journal()->on($on)->allowControlAccounts()
        ->debit('accounts_receivable', $amount, $party ?? $this->ali, rate: $amount->currency->code === 'EGP' ? null : $rate)
        ->credit('sales_revenue', $amount, rate: $amount->currency->code === 'EGP' ? null : $rate)->post());
    $this->credit = fn ($amount, string $rate = '48', string $on = '2027-01-20', string $role = 'accounts_receivable', ?Customer $party = null) => lastItem($this->books->journal()->on($on)->allowControlAccounts()
        ->debit('main_bank', $amount, rate: $amount->currency->code === 'EGP' ? null : $rate)
        ->credit($role, $amount, $party ?? $this->ali, rate: $amount->currency->code === 'EGP' ? null : $rate)->post());
});

afterEach(function () {
    expect($this->books->verifier()->problems())->toBe([]);
});

function lastItem(JournalEntry $entry): OpenItem
{
    return OpenItem::query()->whereIn('line_id', $entry->lines()->pluck('id'))->firstOrFail();
}

function openAmounts(OpenItem ...$items): array
{
    return array_map(fn (OpenItem $item) => [$item->refresh()->open_amount, $item->open_base], $items);
}

it('opens an item for every control account line', function () {
    $entry = $this->books->journal()->on('2027-01-10')->allowControlAccounts()
        ->debit('accounts_receivable', usd('60'), $this->ali, rate: '48', dueOn: '2027-02-10', reference: 'INV-1')
        ->debit('accounts_receivable', usd('40'), $this->ali, rate: '48')
        ->credit('sales_revenue', usd('100'), rate: '48')->post();

    $items = $this->items->behind($entry);

    expect($items)->toHaveCount(2)
        ->and($items[0]->only(['amount', 'base_amount', 'open_amount', 'open_base', 'currency', 'reference']))->toBe(['amount' => 4000, 'base_amount' => 192000, 'open_amount' => 4000, 'open_base' => 192000, 'currency' => 'USD', 'reference' => null])
        ->and($items[0]->due_on->format('Y-m-d'))->toBe('2027-01-10')
        ->and($items[1]->due_on->format('Y-m-d'))->toBe('2027-02-10')
        ->and($items[1]->posted_on->format('Y-m-d'))->toBe('2027-01-10')
        ->and($items[1]->side)->toBe(Side::Debit)
        ->and($items[1]->reference)->toBe('INV-1')
        ->and($items[1]->party()->first()->is($this->ali))->toBeTrue()
        ->and($items[1]->line()->first()->account->is($items[1]->account()->first()))->toBeTrue()
        ->and($items[1]->money()->amount())->toBe('60.00');
});

it('opens nothing for drafts and other accounts', function () {
    $this->books->journal()->on('2027-01-10')->debit('main_cash', egp('1'), $this->ali)->credit('capital', egp('1'))->post();
    $draft = $this->books->journal()->on('2027-01-10')->allowControlAccounts()->debit('accounts_receivable', egp('1'), $this->ali)->credit('capital', egp('1'))->saveDraft();
    expect(OpenItem::query()->count())->toBe(0);

    $this->books->ledger()->postDraft($draft, allowControlAccounts: true);
    expect(OpenItem::query()->count())->toBe(1);
});

it('lists what is open for a party, first due first', function () {
    $late = ($this->sale)(egp('30'), on: '2027-01-15');
    $early = ($this->sale)(egp('20'), on: '2027-01-05');
    $dollars = ($this->sale)(usd('1'));
    $credit = ($this->credit)(egp('20'));
    ($this->sale)(egp('9'), party: Customer::query()->create(['name' => 'Mona']));

    expect($this->items->of($this->ali)->modelKeys())->toBe([$early->id, $dollars->id, $late->id, $credit->id])
        ->and($this->items->of($this->ali, Side::Debit, 'EGP')->modelKeys())->toBe([$early->id, $late->id])
        ->and($this->items->of($this->ali, account: $this->books->account('2120')))->toHaveCount(0);

    $this->items->settle($early, $credit);
    expect($this->items->of($this->ali)->modelKeys())->toBe([$dollars->id, $late->id]);
});

it('finds the items of an item, an entry or a document', function () {
    Books::salesRule($this->books);
    $invoice = Invoice::issue();
    $entry = $this->books->record($invoice, 'issued');

    expect($this->items->behind($invoice)->modelKeys())->toBe($this->items->behind($entry)->modelKeys())->toHaveCount(1)
        ->and($this->items->behind($this->items->behind($entry)[0]))->toHaveCount(1)
        ->and($this->items->behind(Invoice::issue()))->toHaveCount(0);
});

it('settles in part and then in full, in either order of the items', function () {
    $sale = ($this->sale)(egp('100'));
    $credit = ($this->credit)(egp('70'));

    [$first] = $this->items->settle($credit, $sale, egp('50'));
    expect(openAmounts($sale, $credit))->toBe([[5000, 5000], [2000, 2000]])
        ->and($first->debit_item_id)->toBe($sale->id)
        ->and($first->money()->amount())->toBe('50.00')
        ->and($first->settled_on->format('Y-m-d'))->toBe('2027-01-20')
        ->and($first->exchange_entry_id)->toBeNull();

    $this->items->settle($sale, $credit);
    expect(openAmounts($sale, $credit))->toBe([[3000, 3000], [0, 0]])->and($credit->isOpen())->toBeFalse();
});

it('posts the exchange difference when the rate moved', function (string $creditRate, string $gain, string $loss) {
    $sale = ($this->sale)(usd('100'), '48');
    $credit = ($this->credit)(usd('100'), $creditRate);

    [$settlement] = $this->items->settle($sale, $credit);

    expect($this->books->balance('1201')->base->amount())->toBe('0.00')
        ->and($this->books->balance('1201')->in('USD')->amount())->toBe('0.00')
        ->and($this->books->balance('4301')->base->amount())->toBe($gain)
        ->and($this->books->balance('5310')->base->amount())->toBe($loss)
        ->and($settlement->exchangeEntry->lines()->count())->toBe(2);
})->with(['gain' => ['50', '200.00', '0.00'], 'loss' => ['47.5', '0.00', '50.00']]);

it('never loses a piaster over many partial settlements', function () {
    $sale = ($this->sale)(usd('10'), '48.335');

    foreach (['3.33', '3.33', '0.01', '3.33'] as $amount) {
        $this->items->settle($sale, ($this->credit)(usd($amount), '49.117'));
    }

    expect(openAmounts($sale))->toBe([[0, 0]])->and($this->books->balance('1201')->base->isZero())->toBeTrue();
});

it('brings an advance and an invoice on different accounts together', function () {
    $advance = ($this->credit)(usd('60'), '50', '2027-01-05', 'customer_advances');
    $sale = ($this->sale)(usd('100'), '48');

    $settlements = $this->items->settle($sale, $advance);

    expect($settlements)->toHaveCount(2)
        ->and(openAmounts($sale, $advance))->toBe([[4000, 192000], [0, 0]])
        ->and($this->books->balance('2120')->base->isZero())->toBeTrue()
        ->and($this->books->balance('1201')->base->amount())->toBe('1920.00')
        ->and($this->books->balance('4301')->base->amount())->toBe('120.00')
        ->and($settlements[0]->transferEntry->is($settlements[1]->transferEntry))->toBeTrue();

    // Either half stands for the whole.
    $this->items->undo($settlements[1]);
    expect(openAmounts($sale, $advance))->toBe([[10000, 480000], [6000, 300000]])
        ->and($this->books->balance('4301')->base->isZero())->toBeTrue()
        ->and($this->books->balance('2120')->in('USD')->amount())->toBe('60.00')
        ->and(fn () => $this->items->undo($settlements[0]))->toThrow(SettlementUndone::class);
});

it('undoes a settlement with its exchange difference', function () {
    $sale = ($this->sale)(usd('100'), '48');
    $credit = ($this->credit)(usd('100'), '50');
    [$settlement] = $this->items->settle($sale, $credit, on: '2027-02-01');

    $this->items->undo($settlement, '2027-01-02');

    expect(openAmounts($sale, $credit))->toBe([[10000, 480000], [10000, 500000]])
        ->and($settlement->refresh()->undone_on->format('Y-m-d'))->toBe('2027-02-01')
        ->and($settlement->isActive())->toBeFalse()
        ->and($this->books->balance('4301')->base->isZero())->toBeTrue()
        ->and(fn () => $this->items->undo($settlement))->toThrow(SettlementUndone::class);

    $this->items->settle($sale, $credit);
    expect(openAmounts($sale, $credit))->toBe([[0, 0], [0, 0]]);
});

it('refuses items that cannot settle each other', function (Closure $items, string $message) {
    [$one, $other] = $items->call($this);
    expect(fn () => $this->items->settle($one, $other))->toThrow(InvalidSettlement::class, $message);
})->with([
    'same side' => [fn () => [($this->sale)(egp('1')), ($this->sale)(egp('1'))], 'same side'],
    'currencies' => [fn () => [($this->sale)(egp('1')), ($this->credit)(usd('1'))], 'one is in EGP'],
    'parties' => [fn () => [($this->sale)(egp('1')), ($this->credit)(egp('1'), party: Customer::query()->create(['name' => 'Mona']))], 'different parties'],
]);

it('refuses a wrong amount or date', function () {
    $sale = ($this->sale)(egp('100'));
    $credit = ($this->credit)(egp('70'));

    expect(fn () => $this->items->settle($sale, $credit, egp('70.01')))->toThrow(OverSettlement::class, 'Only 70.00 EGP')
        ->and(fn () => $this->items->settle($sale, $credit, egp('0')))->toThrow(InvalidSettlement::class)
        ->and(fn () => $this->items->settle($sale, $credit, egp('-1')))->toThrow(InvalidSettlement::class)
        ->and(fn () => $this->items->settle($sale, $credit, usd('1')))->toThrow(CurrencyMismatch::class)
        ->and(fn () => $this->items->settle($sale, $credit, on: '2027-01-19'))->toThrow(InvalidSettlement::class, 'before both exist');

    $this->items->settle($sale, $credit);
    expect(fn () => $this->items->settle($sale, $credit))->toThrow(OverSettlement::class);
});

it('stays within one entity', function () {
    $other = Books::open('OTHER')->openItems();
    $sale = ($this->sale)(egp('100'));
    $credit = ($this->credit)(egp('70'));
    [$settlement] = $this->items->settle($sale, $credit);

    expect(fn () => $other->settle($sale, $credit))->toThrow(EntityMismatch::class)
        ->and(fn () => $other->undo($settlement))->toThrow(EntityMismatch::class);
});

it('settles today when the month is closed', function () {
    $this->travelTo('2027-02-05');
    $sale = ($this->sale)(usd('100'), '48');
    $credit = ($this->credit)(usd('100'), '50');
    $this->books->periods()->close($this->books->periods()->on('2027-01-10'));

    [$settlement] = $this->items->settle($sale, $credit);
    expect($settlement->settled_on->format('Y-m-d'))->toBe('2027-02-05')
        ->and($settlement->exchangeEntry->entry_date->format('Y-m-d'))->toBe('2027-02-05');

    $this->items->undo($settlement);
    expect(fn () => $this->items->settle($sale, $credit, on: '2027-01-25'))->toThrow(PeriodClosed::class)
        ->and(openAmounts($sale, $credit))->toBe([[10000, 480000], [10000, 500000]]);
});

it('closes the items of a reversed entry, unless they were settled', function () {
    $sale = ($this->sale)(usd('100'), '48');
    $this->books->reverse($sale->line->entry);
    expect(openAmounts($sale))->toBe([[0, 0]])->and($this->items->of($this->ali))->toHaveCount(0);

    $sale = ($this->sale)(usd('100'), '48');
    $credit = ($this->credit)(usd('40'), '50');
    [$settlement] = $this->items->settle($sale, $credit);

    expect(fn () => $this->books->reverse($sale->line->entry))->toThrow(ItemSettled::class, 'already settled')
        ->and(fn () => $this->books->reverse($settlement->exchangeEntry))->toThrow(ItemSettled::class, 'Undo the settlement');

    $this->items->release($sale->line->entry);
    $this->books->reverse($sale->line->entry);
    expect(openAmounts($sale, $credit))->toBe([[0, 0], [4000, 200000]]);
});

it('notices items that no longer explain the balance', function () {
    ($this->sale)(egp('100'));
    DB::table('acc_open_items')->update(['open_amount' => 1]);

    expect($this->books->verifier()->problems())->toHaveCount(2)
        ->sequence(fn ($line) => $line->toContain('does not match its settlements'), fn ($line) => $line->toContain('do not add up'));

    // Put back what the test broke, so that the check after it passes.
    DB::table('acc_open_items')->update(['open_amount' => DB::raw('amount')]);
});

it('undoes everything when a step fails', function () {
    $sale = ($this->sale)(usd('100'), '48');
    $credit = ($this->credit)(usd('100'), '50');
    DB::table('acc_account_roles')->where('role', 'fx_gain_realized')->delete();

    expect(fn () => $this->items->settle($sale, $credit))->toThrow(AccountRoleNotMapped::class)
        ->and(Settlement::query()->count())->toBe(0)
        ->and(openAmounts($sale, $credit))->toBe([[10000, 480000], [10000, 500000]]);
});

it('records what was settled and what was reopened', function () {
    [$sale, $credit] = [($this->sale)(egp('100')), ($this->credit)(egp('30'))];
    [$settlement] = $this->items->settle($credit, $sale);
    $events = fn (string $event) => DB::table('acc_audit_events')->where('event', $event)->get()->map(fn ($row) => [$row->entity_id, json_decode($row->payload, true)])->all();

    expect($events('items.settled'))->toBe([[$this->books->entity->id, ['amount' => '30.00 EGP', 'debit_item' => $sale->id, 'credit_item' => $credit->id]]]);

    $this->items->undo($settlement);
    expect($events('items.reopened'))->toBe([[$this->books->entity->id, ['amount' => '30.00 EGP']]]);
});

it('keeps an item open down to its last unit', function () {
    [$sale, $credit] = [($this->sale)(egp('1')), ($this->credit)(egp('0.99'))];
    expect($sale->isUntouched())->toBeTrue()->and($sale->isOpen())->toBeTrue();

    $this->items->settle($sale, $credit);
    expect($sale->refresh()->isOpen())->toBeTrue()
        ->and($sale->isUntouched())->toBeFalse()
        ->and($this->items->of($this->ali)->modelKeys())->toBe([$sale->id]);

    $this->items->settle($sale, ($this->credit)(egp('0.01')));
    expect($sale->refresh()->isOpen())->toBeFalse()->and($this->items->of($this->ali))->toBeEmpty();
});

it('says why items cannot be settled', function (Closure $act, string $message, Closure $context) {
    [$sale, $credit] = [($this->sale)(egp('100')), ($this->credit)(egp('30'))];
    $other = Books::open('OTHER');

    try {
        $act($this->items, $sale, $credit, $other, $this->books);
        $this->fail('Nothing was thrown.');
    } catch (AccountingException $exception) {
        expect($exception->getMessage())->toBe(strtr($message, ['{sale}' => $sale->id, '{entry}' => $sale->line->entry->number]))
            ->and($exception->context())->toBe($context($sale, $credit));
    }
})->with([
    'too much' => [fn ($items, $sale, $credit) => $items->settle($sale, $credit, egp('31')), 'Only 30.00 EGP is open, 31.00 EGP given.', fn () => ['open' => '30.00 EGP', 'given' => '31.00 EGP']],
    'other money' => [fn ($items, $sale, $credit) => $items->settle($sale, $credit, usd('1')), 'The items are in EGP, not USD.', fn () => ['expected' => 'EGP', 'actual' => 'USD']],
    'same side' => [fn ($items, $sale) => $items->settle($sale, $sale), 'The items cannot settle each other: they are on the same side.', fn ($sale) => ['item' => $sale->id, 'other_item' => $sale->id]],
    'too early' => [fn ($items, $sale, $credit) => $items->settle($sale, $credit, on: '2027-01-19'), 'Items cannot be settled before both exist, on 2027-01-20.', fn () => ['date' => '2027-01-19']],
    'other entity' => [fn ($items, $sale, $credit, $other) => $other->openItems()->settle($sale, $credit), 'The open item does not belong to entity [OTHER].', fn ($sale) => ['entity' => 'OTHER', 'item' => $sale->id]],
    'settlement of another entity' => [fn ($items, $sale, $credit, $other) => $other->openItems()->undo($items->settle($sale, $credit)[0]), 'The settlement does not belong to entity [OTHER].', fn () => ['entity' => 'OTHER', 'settlement' => Settlement::query()->value('id')]],
    'undone twice' => [function ($items, $sale, $credit) {
        [$settlement] = $items->settle($sale, $credit);
        $items->undo($settlement);
        $items->undo($settlement);
    }, 'The settlement was already undone.', fn () => ['settlement' => Settlement::query()->value('id')]],
    'reversing what is settled' => [function ($items, $sale, $credit, $other, $books) {
        $items->settle($sale, $credit);
        $books->reverse($sale->line->entry, '2027-01-25');
    }, 'Entry [{entry}] is already settled with other entries. Undo those settlements first.', fn ($sale) => ['entry' => $sale->line->entry_id, 'item' => $sale->id]],
]);

it('mirrors a credit item in a reversal too', function () {
    $credit = ($this->credit)(usd('30'));
    $reversal = $this->books->reverse($credit->line->entry, '2027-01-25');
    $settlement = Settlement::query()->sole();

    expect($settlement->credit_item_id)->toBe($credit->id)
        ->and($settlement->debitItem->line->entry_id)->toBe($reversal->id)
        ->and($settlement->settled_on->format('Y-m-d'))->toBe('2027-01-25')
        ->and(openAmounts($credit, $settlement->debitItem))->toBe([[0, 0], [0, 0]]);
});

it('still lists an item with one unit left, in either currency', function () {
    $sale = ($this->sale)(egp('10'));
    $this->items->settle($sale, ($this->credit)(egp('9.99')));

    expect($this->items->of($this->ali)->sole()->only(['id', 'open_amount']))->toBe(['id' => $sale->id, 'open_amount' => 1])
        ->and($sale->refresh()->isOpen())->toBeTrue()
        ->and($sale->isUntouched())->toBeFalse();

    // Worth so little that it is nothing in the base currency.
    $tiny = ($this->sale)(usd('0.02'), '0.2');
    $this->items->settle($tiny, ($this->credit)(usd('0.01'), '0.2'));

    expect(openAmounts($tiny))->toBe([[1, 0]])
        ->and($tiny->isUntouched())->toBeFalse()
        ->and($this->items->of($this->ali, currency: 'USD')->modelKeys())->toBe([$tiny->id]);
});

it('names both items in the entry that brings them together', function () {
    $invoice = $this->books->documents()->invoice($this->ali)->on('2027-01-10')->line('A', '10')->issue();
    $advance = ($this->credit)(egp('10'), role: 'customer_advances');
    [$settlement] = $this->items->settle($this->items->behind($invoice)[0], $advance);

    expect($settlement->transferEntry->memo)->toBe("Settlement of INV-2027-000001 with item {$advance->id}");
});
