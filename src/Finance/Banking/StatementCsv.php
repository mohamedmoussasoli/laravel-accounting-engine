<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Banking;

use DateTimeImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidStatement;

/**
 * Reads the CSV file a bank gives. Every bank names its columns in its own
 * way, so say which is which. The first line holds the names.
 */
final readonly class StatementCsv
{
    private const array COLUMNS = ['date', 'amount', 'in', 'out', 'description', 'reference'];

    /** @var array<string, string> */
    private array $columns;

    /**
     * @param  array<string, string>  $columns  the bank's name for "date", for "amount" or both "in" and "out", and if there are any for "description" and "reference"
     * @param  string  $dateFormat  as in PHP's date(), such as d/m/Y
     */
    public function __construct(array $columns, private string $dateFormat = 'Y-m-d', private string $delimiter = ',')
    {
        $isSound = isset($columns['date'])
            && isset($columns['amount']) !== (isset($columns['in'], $columns['out']))
            && array_diff(array_keys($columns), self::COLUMNS) === [];

        $this->columns = $isSound ? $columns : throw new InvalidStatement(
            'Name the columns "date" and either "amount" or both "in" and "out", and if you like "description" and "reference".',
        );
    }

    /**
     * Lines without any amount, such as a balance brought forward, are left out.
     *
     * @return list<StatementRow>
     */
    public function read(string $csv, Currency|string $currency): array
    {
        /** @var resource $stream */
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? '');
        rewind($stream);

        $positions = $this->positions(fgetcsv($stream, separator: $this->delimiter, escape: '') ?: []);
        $rows = [];

        for ($line = 2; ($cells = fgetcsv($stream, separator: $this->delimiter, escape: '')) !== false; $line++) {
            $cell = fn (string $column): string => isset($positions[$column]) ? trim((string) ($cells[$positions[$column]] ?? '')) : '';
            $amount = $this->amount($cell, $line, Currency::of($currency));

            if (! $amount->isZero()) {
                $rows[] = new StatementRow($this->date($cell('date'), $line), $amount, $cell('description') ?: null, $cell('reference') ?: null);
            }
        }

        fclose($stream);

        return $rows;
    }

    /**
     * @param  array<array-key, string|null>  $header
     * @return array<string, int> where each column is
     */
    private function positions(array $header): array
    {
        $names = array_map(fn (?string $name): string => trim((string) $name), array_values($header));

        return array_map(function (string $name) use ($names): int {
            $position = array_search($name, $names, true);

            return $position === false ? throw new InvalidStatement("The file has no column [{$name}].", ['column' => $name]) : $position;
        }, $this->columns);
    }

    /**
     * @param  callable(string): string  $cell
     */
    private function amount(callable $cell, int $line, Currency $currency): Money
    {
        if (isset($this->columns['amount'])) {
            return $this->money($cell('amount'), $line, $currency);
        }

        // Some banks write money out below zero, and some do not.
        return $this->money($cell('in'), $line, $currency)->minus($this->money($cell('out'), $line, $currency)->abs());
    }

    private function money(string $text, int $line, Currency $currency): Money
    {
        $plain = str_replace([',', ' ', "\u{A0}"], '', $text);
        $plain = preg_replace('/^\((.+)\)$/', '-$1', $plain) ?? '';

        if (in_array($plain, ['', '-'], true)) {
            return Money::zero($currency);
        }

        return preg_match('/^[+-]?\d+(\.\d+)?$/D', $plain) === 1 ? Money::of($plain, $currency) : throw new InvalidStatement(
            "Line {$line} of the file has [{$text}] where an amount should be.",
            ['line' => $line, 'value' => $text],
        );
    }

    private function date(string $text, int $line): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat("!{$this->dateFormat}", $text);

        return $date !== false && DateTimeImmutable::getLastErrors() === false ? $date : throw new InvalidStatement(
            "Line {$line} of the file has [{$text}] where a date like {$this->dateFormat} should be.",
            ['line' => $line, 'value' => $text],
        );
    }
}
