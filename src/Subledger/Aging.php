<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Subledger;

use Carbon\CarbonImmutable;
use JsonSerializable;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

/**
 * What is open on a day, by how long it is overdue. The total is the balance
 * of the accounts on that day.
 */
final readonly class Aging implements JsonSerializable
{
    /**
     * @param  list<int>  $days  where each bucket of overdue days ends
     * @param  list<AgingRow>  $rows
     */
    public function __construct(
        public Currency $currency,
        public CarbonImmutable $asOf,
        public array $days,
        public array $rows,
    ) {}

    /**
     * @return non-empty-list<string> such as "not_due", "1-30", "31-60" and "61+"
     */
    public function labels(): array
    {
        $labels = ['not_due'];
        $from = 1;

        foreach ($this->days as $day) {
            $labels[] = "{$from}-{$day}";
            $from = $day + 1;
        }

        return [...$labels, "{$from}+"];
    }

    public function total(): Money
    {
        return array_reduce($this->rows, fn (Money $sum, AgingRow $row): Money => $sum->plus($row->total()), Money::zero($this->currency));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'currency' => $this->currency->code,
            'as_of' => $this->asOf->format('Y-m-d'),
            'rows' => array_map(fn (AgingRow $row): array => ['party_type' => $row->party->type, 'party_id' => $row->party->id, 'name' => $row->party->displayName()]
                + array_combine($this->labels(), array_map(fn (Money $bucket): string => $bucket->amount(), $row->buckets))
                + ['unapplied' => $row->unapplied->amount(), 'total' => $row->total()->amount()], $this->rows),
            'total' => $this->total()->amount(),
        ];
    }

    public function toCsv(): string
    {
        return Csv::write(
            ['party', ...$this->labels(), 'unapplied', 'total'],
            array_map(fn (AgingRow $row): array => [$row->party->displayName(), ...$row->buckets, $row->unapplied, $row->total()], $this->rows),
        );
    }
}
