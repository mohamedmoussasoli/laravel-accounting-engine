<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use MohamedMoussaSoli\Accounting\Tests\DatabaseTestCase;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;

// MySQL commits when a trigger is created, so these tests cannot run inside one transaction.
uses(DatabaseTestCase::class, DatabaseMigrations::class);

it('refuses raw changes to posted entries once protected', function () {
    $this->books = Books::open();
    $this->entry = $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('10'))->credit('capital', egp('10'))->post();
    $draft = $this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft();

    $this->artisan('accounting:protect')->assertSuccessful();
    $this->artisan('accounting:protect')->assertSuccessful();

    $id = $this->entry->id;
    $line = (array) DB::table('acc_journal_lines')->where('entry_id', $id)->first();
    $attempts = [
        fn () => DB::table('acc_journal_entries')->where('id', $id)->update(['memo' => 'x']),
        fn () => DB::table('acc_journal_lines')->where('entry_id', $id)->update(['debit' => 5]),
        fn () => DB::table('acc_journal_lines')->where('entry_id', $id)->delete(),
        fn () => DB::table('acc_journal_lines')->insert(['id' => 999, 'line_no' => 9] + $line),
        fn () => DB::table('acc_journal_lines')->where('entry_id', $draft->id)->update(['entry_id' => $id, 'line_no' => 20 + random_int(1, 9)]),
        fn () => DB::table('acc_journal_entries')->where('id', $id)->delete(),
    ];

    foreach ($attempts as $attempt) {
        expect(fn () => DB::transaction($attempt))->toThrow(QueryException::class, 'Posted accounting entries cannot change');
    }

    // The engine itself still works.
    $this->books->ledger()->postDraft($draft);
    $this->books->reverse($this->entry);
    $this->books->ledger()->deleteDraft($this->books->journal()->on('2027-01-01')->debit('main_cash', egp('1'))->credit('capital', egp('1'))->saveDraft());
    expect($this->books->verifier()->problems())->toBe([]);

    $this->artisan('accounting:protect', ['--drop' => true])->assertSuccessful();
    expect(DB::table('acc_journal_entries')->where('id', $id)->update(['memo' => 'x']))->toBe(1);
});
