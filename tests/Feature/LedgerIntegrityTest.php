<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

beforeEach(function () {
    $this->books = Books::open();
    $this->entry = $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('10'))->post();
});

it('finds nothing wrong with a healthy ledger', function () {
    $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('9'))->saveDraft();

    expect($this->books->verifier()->problems())->toBe([]);
    $this->artisan('accounting:verify')->expectsOutputToContain('[ACME] is correct.')->assertSuccessful();
});

it('detects changes made behind the engine', function (Closure $tamper, string $message) {
    $tamper($this->entry->id);

    expect(implode("\n", $this->books->verifier()->problems()))->toContain($message);
    $this->artisan('accounting:verify', ['entity' => 'ACME'])->expectsOutputToContain('problems')->assertFailed();
})->with([
    'changed line' => [fn ($id) => DB::table('acc_journal_lines')->where('entry_id', $id)->where('debit', '>', 0)->update(['debit' => 1100, 'base_debit' => 1100]), 'does not balance'],
    'changed total' => [fn ($id) => DB::table('acc_journal_entries')->where('id', $id)->update(['total' => 5]), 'does not balance'],
    'deleted lines' => [fn ($id) => DB::table('acc_journal_lines')->where('entry_id', $id)->delete(), 'does not balance'],
    'changed balance' => [fn () => DB::table('acc_account_balances')->limit(1)->update(['debit' => 1]), 'does not match its lines'],
    'missing balance' => [fn () => DB::table('acc_account_balances')->delete(), 'does not match its lines'],
    'missing entry' => [fn () => DB::table('acc_number_sequences')->where('key', 'like', 'entry%')->update(['value' => 2]), 'reached 2 but has 1 entries'],
    'rescaled currency' => [fn () => DB::table('acc_currencies')->update(['minor_units' => 3]), 'was used with 3 decimals'],
]);

it('lists its findings word for word', function () {
    $entry = $this->entry->id;
    $key = DB::table('acc_journal_entries')->where('id', $entry)->value('sequence_key');
    DB::table('acc_number_sequences')->insert(['entity_id' => $this->books->entity->id, 'key' => 'entry:lost', 'value' => 1]);
    DB::table('acc_number_sequences')->insert(['entity_id' => $this->books->entity->id, 'key' => 'entry:unused', 'value' => 0]);
    DB::table('acc_number_sequences')->where('key', $key)->update(['value' => 3]);
    DB::table('acc_currencies')->where('code', 'EGP')->update(['minor_units' => 3]);
    DB::table('acc_journal_entries')->where('id', $entry)->update(['total' => 5]);

    expect($this->books->verifier()->problems())->toEqualCanonicalizing([
        'Currency EGP was used with 3 decimals but is configured with 2.',
        "Entry {$this->entry->number} does not balance: total 5, debit 1000, credit 1000.",
        "Sequence {$key} reached 3 but has 1 entries.",
        'Sequence entry:lost reached 1 but has 0 entries.',
    ]);
});

it('records that balances were rebuilt', function () {
    $this->books->verifier()->rebuildBalances();

    expect(DB::table('acc_audit_events')->where('event', 'balances.rebuilt')->pluck('entity_id')->all())->toBe([$this->books->entity->id]);
});

it('rebuilds balances from the lines', function () {
    DB::table('acc_account_balances')->update(['debit' => 1, 'credit' => 7]);
    $other = Books::open('OTHER');
    $other->journal()->on('2027-01-01')->debit('main_cash', egp('3'))->credit('capital', egp('3'))->post();

    $this->artisan('accounting:verify', ['entity' => 'ACME', '--rebuild' => true])->assertSuccessful();

    expect($this->books->balance('1101')->in('EGP')->amount())->toBe('10.00')->and($other->balance('1101')->base->amount())->toBe('3.00');
});

it('has a database check on every line', function () {
    $line = (array) DB::table('acc_journal_lines')->first();

    expect(fn () => DB::transaction(fn () => DB::table('acc_journal_lines')->insert(['id' => 999, 'line_no' => 9, 'debit' => 5, 'credit' => 5] + $line)))->toThrow(QueryException::class);
})->skip(fn () => DB::getDriverName() === 'sqlite', 'SQLite cannot add a check to an existing table.');

it('only numbers inside a transaction', function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    app(Sequences::class)->lockLedger($this->books->entity);
})->throws(LogicException::class);

/*
 * Whatever sequence of valid and invalid operations happens, the ledger must
 * stay provable. The seed is fixed, so a failure can be repeated.
 */
it('stays correct through random operations', function (int $seed) {
    mt_srand($seed);

    $books = $this->books;
    $roles = ['main_cash', 'main_bank', 'capital', 'sales_revenue', 'rent_expense', 'general_expense', 'inventory'];
    $rates = ['EGP' => null, 'USD' => '48.335', 'KWD' => '156.4021', 'JPY' => '0.3127', 'EUR' => '53.77777'];
    $pick = fn (array $items) => $items[array_rand($items)];
    $refused = $accepted = 0;

    for ($step = 0; $step < 150; $step++) {
        try {
            $action = mt_rand(1, 10);

            if ($action <= 6) {
                $currency = array_rand($rates);
                $total = Money::ofMinor(mt_rand(1, 10_000_000), $currency);
                $journal = $books->journal()->on(sprintf('2027-%02d-%02d', mt_rand(1, 4), mt_rand(1, 28)))
                    ->debit($pick($roles), $total, rate: $rates[$currency]);

                foreach ($total->split(mt_rand(1, 5)) as $part) {
                    $journal->credit($pick($roles), $part, rate: $rates[$currency]);
                }

                mt_rand(0, 9) === 0 ? $journal->saveDraft() : $journal->post();
            } elseif ($action === 7) {
                $books->journal()->on('2027-01-01')->debit('main_cash', egp((string) mt_rand(1, 50)))->credit('capital', egp((string) mt_rand(1, 50)))->post();
            } elseif ($action === 8) {
                $books->reverse(JournalEntry::query()->inRandomOrder(mt_rand())->first());
            } elseif ($action === 9) {
                $books->ledger()->postDraft(JournalEntry::query()->where('status', 'draft')->firstOrFail());
            } else {
                DB::transaction(function () use ($books): void {
                    $books->journal()->on('2027-02-02')->debit('main_cash', egp('9'))->credit('capital', egp('9'))->post();
                    throw new RuntimeException('rolled back');
                });
            }

            $accepted++;
        } catch (AccountingException|RuntimeException) {
            $refused++;
        }

        if ($step % 25 === 24) {
            expect($books->verifier()->problems())->toBe([]);
        }
    }

    expect($accepted)->toBeGreaterThan(50)->and($refused)->toBeGreaterThan(5);

    foreach (['2027-01-15', '2027-02-28', '2027-03-03', '2027-12-31'] as $day) {
        $report = $books->trialBalance('2027-01-10', $day);

        expect($report->isBalanced())->toBeTrue();

        foreach ($report->rows as $row) {
            if (! $row->account->is_group) {
                $ledger = $books->generalLedger($row->account, '2027-01-10', $day);
                expect($ledger->lines->last()?->balance->minor ?? $ledger->opening->minor)->toBe($ledger->closing->minor)
                    ->and($row->closing->abs()->minor)->toBe($ledger->closing->abs()->minor);
            }
        }
    }
})->with([1, 2027, 777]);
