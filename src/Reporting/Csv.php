<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;

final class Csv
{
    /**
     * @param  list<string>  $header
     * @param  iterable<array<array-key, Money|string|int|null>>  $rows
     */
    public static function write(array $header, iterable $rows): string
    {
        /** @var resource $stream */
        $stream = fopen('php://temp', 'r+b');

        fputcsv($stream, $header, escape: '');

        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::cell(...), $row), escape: '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * Spreadsheets run text that starts like a formula, so it gets a quote in
     * front. Amounts are ours and stay plain numbers.
     */
    private static function cell(Money|string|int|null $value): string
    {
        if ($value instanceof Money) {
            return $value->amount();
        }

        $value = (string) $value;

        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'{$value}" : $value;
    }
}
