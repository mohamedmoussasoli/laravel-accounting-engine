<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Support\Sequences;
use MohamedMoussaSoli\Accounting\Ledger\Periods;

/**
 * Numbers payments and documents without gaps, one sequence per kind and year.
 */
final readonly class Numbering
{
    public function __construct(private Entity $entity, private Sequences $sequences, private Periods $periods) {}

    public function next(string $kind, CarbonImmutable $date): string
    {
        $format = (string) config("accounting.finance.numbers.{$kind}", strtoupper($kind).'-{year}-{number}');
        $year = $this->periods->on($date)->fiscalYear;
        $value = $this->sequences->next($this->entity, $kind.(str_contains($format, '{year}') ? ":year:{$year->id}" : ''));

        return strtr($format, [
            '{year}' => $year->name,
            '{number}' => str_pad((string) $value, (int) config('accounting.entries.number_padding'), '0', STR_PAD_LEFT),
        ]);
    }
}
