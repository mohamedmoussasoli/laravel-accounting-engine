<?php

declare(strict_types=1);

use MohamedMoussaSoli\Accounting\Exceptions\InvalidStatement;
use MohamedMoussaSoli\Accounting\Finance\Banking\StatementCsv;
use MohamedMoussaSoli\Accounting\Finance\Banking\StatementRow;

$read = fn (StatementCsv $file, string $csv, string $currency = 'EGP') => array_map(
    fn (StatementRow $row) => [$row->date->format('Y-m-d'), $row->amount->amount(), $row->description, $row->reference],
    $file->read($csv, $currency),
);

it('reads a file with one column of amounts', function () use ($read) {
    $file = new StatementCsv(['date' => 'Date', 'amount' => 'Amount', 'description' => 'Details', 'reference' => 'Ref']);

    expect($read($file, "\xEF\xBB\xBFDate,Ref, Amount ,Details\n2027-01-05,A1,\"1,250.75\",\"Rent, shop\"\n2027-01-06,,-3,\n\n2027-01-07,,(1 000.5),Fee\r\n2027-01-08,,+2,x\n"))->toBe([
        ['2027-01-05', '1250.75', 'Rent, shop', 'A1'],
        ['2027-01-06', '-3.00', null, null],
        ['2027-01-07', '-1000.50', 'Fee', null],
        ['2027-01-08', '2.00', 'x', null],
    ]);
});

it('reads a file with money in and out apart', function () use ($read) {
    $file = new StatementCsv(['date' => 'التاريخ', 'in' => 'دائن', 'out' => 'مدين'], 'd/m/Y', ';');

    expect($read($file, "التاريخ;مدين;دائن;الرصيد\n01/02/2027;;;500\n01/02/2027;10;;490\n02/02/2027;-5;0.00;485\n03/02/2027;-;7.125;492", 'KWD'))->toBe([
        ['2027-02-01', '-10.000', null, null],
        ['2027-02-02', '-5.000', null, null],
        ['2027-02-03', '7.125', null, null],
    ]);
});

it('reads a file without lines', function () {
    expect((new StatementCsv(['date' => 'Date', 'amount' => 'Amount']))->read('Date,Amount', 'EGP'))->toBe([]);
});

it('refuses columns that do not say enough', function (array $columns) {
    expect(fn () => new StatementCsv($columns))->toThrow(InvalidStatement::class, 'Name the columns');
})->with([
    'no date' => [['amount' => 'A']],
    'no amount' => [['date' => 'D']],
    'only money in' => [['date' => 'D', 'in' => 'I']],
    'both ways' => [['date' => 'D', 'amount' => 'A', 'in' => 'I', 'out' => 'O']],
    'an unknown one' => [['date' => 'D', 'amount' => 'A', 'balance' => 'B']],
]);

it('says which line it cannot read', function (string $csv, string $message) {
    expect(fn () => (new StatementCsv(['date' => 'Date', 'amount' => 'Amount'], 'd/m/Y'))->read($csv, 'EGP'))->toThrow(InvalidStatement::class, $message);
})->with([
    'nothing at all' => ['', 'no column [Date]'],
    'another file' => ["Date,Sum\n", 'no column [Amount]'],
    'words for an amount' => ["Date,Amount\n01/02/2027,1\n01/02/2027,ten", 'Line 3 of the file has [ten]'],
    'an amount in another style' => ["Date,Amount\n01/02/2027,1.250.75", 'Line 2'],
    'a line break after an amount' => ["Date,Amount\n01/02/2027,\"1-\"", 'Line 2'],
    'words for a date' => ["Date,Amount\nyesterday,1", 'Line 2 of the file has [yesterday] where a date like d/m/Y'],
    'a day that does not exist' => ["Date,Amount\n31/02/2027,1", '[31/02/2027]'],
    'a line that is too short' => ["Amount,Date\n5", 'has [] where a date'],
]);

it('refuses more decimals than the currency has', function () {
    expect(fn () => (new StatementCsv(['date' => 'Date', 'amount' => 'Amount']))->read("Date,Amount\n2027-01-01,1.005", 'EGP'))->toThrow(Exception::class);
});
