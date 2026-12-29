<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Balances\EntryActivity;

/**
 * Gains are positive and losses negative. What was realised came with a
 * payment; what was not is only how foreign balances look at a later rate.
 */
final readonly class ExchangeDifferences implements Report
{
    /** The columns, by account role. */
    public const array ROLES = [
        AccountRoles::EXCHANGE_GAIN => 'realized',
        AccountRoles::EXCHANGE_LOSS => 'realized',
        AccountRoles::UNREALIZED_GAIN => 'unrealized',
        AccountRoles::UNREALIZED_LOSS => 'unrealized',
        AccountRoles::FX_ROUNDING => 'rounding',
    ];

    /** Entries with several foreign currencies, of which none explains the difference alone. */
    public const string MIXED = 'mixed';

    /**
     * @param  array<string, array<string, Money>>  $rows  realized, unrealized and rounding, by currency code
     */
    private function __construct(public Currency $currency, public CarbonImmutable $from, public CarbonImmutable $to, public array $rows) {}

    /**
     * @param  array<int, string>  $kinds  a column by account id
     * @param  list<EntryActivity>  $activity
     */
    public static function of(Currency $base, CarbonImmutable $from, CarbonImmutable $to, array $kinds, array $activity): self
    {
        $differences = $foreign = $rows = [];

        foreach ($activity as $line) {
            if (isset($kinds[$line->accountId])) {
                $kind = $kinds[$line->accountId];
                $differences[$line->entryId][$kind] = ($differences[$line->entryId][$kind] ?? Money::zero($base))->minus($line->net);
            } elseif ($line->currency !== $base->code) {
                $foreign[$line->entryId][] = $line;
            }
        }

        foreach ($differences as $entryId => $kindsOfEntry) {
            foreach ($kindsOfEntry as $kind => $amount) {
                foreach (self::explain($amount, $foreign[$entryId] ?? []) as $code => $part) {
                    $rows[$code] ??= array_fill_keys(array_values(self::ROLES), Money::zero($base));
                    $rows[$code][$kind] = $rows[$code][$kind]->plus($part);
                }
            }
        }

        ksort($rows);

        return new self($base, $from, $to, array_filter($rows, fn (array $row): bool => array_filter($row, fn (Money $amount): bool => ! $amount->isZero()) !== []));
    }

    /**
     * Which currencies a difference comes from. When foreign balances only
     * changed in value, as in a revaluation, each one shows its own part.
     *
     * @param  list<EntryActivity>  $foreign  the lines of the entry in other currencies
     * @return array<string, Money>
     */
    private static function explain(Money $difference, array $foreign): array
    {
        $codes = array_values(array_unique(array_map(fn (EntryActivity $line): string => $line->currency, $foreign)));

        if (count($codes) === 1) {
            return [$codes[0] => $difference];
        }

        if ($foreign === [] || array_filter($foreign, fn (EntryActivity $line): bool => ! $line->isValueOnly) !== []) {
            return [self::MIXED => $difference];
        }

        $parts = array_fill_keys($codes, Money::zero($difference->currency));

        foreach ($foreign as $line) {
            $parts[$line->currency] = $parts[$line->currency]->plus($line->net);
        }

        return $parts;
    }

    /**
     * @return array<string, Money> realized, unrealized and rounding
     */
    public function totals(): array
    {
        $totals = array_fill_keys(array_values(self::ROLES), Money::zero($this->currency));

        foreach ($this->rows as $row) {
            foreach ($row as $kind => $amount) {
                $totals[$kind] = $totals[$kind]->plus($amount);
            }
        }

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $amounts = fn (array $row): array => array_map(fn (Money $amount): string => $amount->amount(), $row);

        return [
            'currency' => $this->currency->code,
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'rows' => array_map($amounts, $this->rows),
            'totals' => $amounts($this->totals()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toCsv(): string
    {
        $rows = [];

        foreach ($this->rows as $code => $row) {
            $rows[] = [$code, ...array_values($row)];
        }

        return Csv::write(['currency', 'realized', 'unrealized', 'rounding'], [...$rows, ['Total', ...array_values($this->totals())]]);
    }
}
