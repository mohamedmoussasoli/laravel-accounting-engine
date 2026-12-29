<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Contracts\Report;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Reporting\Csv;

/**
 * What every asset cost, and what is left of it. Everything is in the base
 * currency.
 */
final readonly class AssetRegister implements Report
{
    /**
     * @param  list<AssetRegisterRow>  $rows
     */
    public function __construct(public Currency $currency, public CarbonImmutable $asOf, public array $rows) {}

    public function cost(): Money
    {
        return $this->sum(fn (AssetValue $value): Money => $value->cost);
    }

    public function depreciation(): Money
    {
        return $this->sum(fn (AssetValue $value): Money => $value->depreciation);
    }

    public function bookValue(): Money
    {
        return $this->cost()->minus($this->depreciation());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency->code,
            'as_of' => $this->asOf->format('Y-m-d'),
            'rows' => array_map(fn (AssetRegisterRow $row): array => [
                'number' => $row->asset->number,
                'name' => $row->asset->name,
                'category' => $row->asset->category,
                'cost' => $row->value->cost->amount(),
                'depreciation' => $row->value->depreciation->amount(),
                'book_value' => $row->value->bookValue()->amount(),
            ], $this->rows),
            'cost' => $this->cost()->amount(),
            'depreciation' => $this->depreciation()->amount(),
            'book_value' => $this->bookValue()->amount(),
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
        return Csv::write(
            ['number', 'name', 'category', 'cost', 'depreciation', 'book_value'],
            array_map(fn (AssetRegisterRow $row): array => [
                $row->asset->number, $row->asset->name, $row->asset->category, $row->value->cost, $row->value->depreciation, $row->value->bookValue(),
            ], $this->rows),
        );
    }

    /**
     * @param  callable(AssetValue): Money  $part
     */
    private function sum(callable $part): Money
    {
        return array_reduce($this->rows, fn (Money $sum, AssetRegisterRow $row): Money => $sum->plus($part($row->value)), Money::zero($this->currency));
    }
}
