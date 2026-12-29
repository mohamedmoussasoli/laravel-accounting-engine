<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Tax;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use MohamedMoussaSoli\Accounting\Core\Models\Entity;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDate;
use MohamedMoussaSoli\Accounting\Finance\DocumentKind;
use MohamedMoussaSoli\Accounting\Finance\Models\Document;
use MohamedMoussaSoli\Accounting\Finance\Models\DocumentTax;
use MohamedMoussaSoli\Accounting\Finance\Models\Tax;

final readonly class TaxReporter
{
    public function __construct(private Entity $entity) {}

    public function between(DateTimeInterface|string $from, DateTimeInterface|string $to): TaxReport
    {
        [$from, $to] = [LedgerDate::parse($from), LedgerDate::parse($to)];

        if ($from->isAfter($to)) {
            throw new InvalidDate('A report cannot start after it ends.', ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')]);
        }

        $currency = $this->entity->baseCurrency();
        $taxes = Tax::query()->where('entity_id', $this->entity->id)->get();
        $sums = [];

        foreach (['issued_on', 'voided_on'] as $column) {
            foreach ($this->sums($column, $from, $to) as $row) {
                $kind = DocumentKind::from($row->kind);
                $isAdded = ($column === 'issued_on') !== $kind->isReturn();
                $tax = $taxes->findOrFail($row->tax_id);
                $key = implode('|', [$kind->isSale() ? 0 : 1, $tax->code, $row->percent, (int) $row->is_recoverable]);

                [$taxable, $amount] = [Money::ofMinor((string) $row->taxable, $currency), Money::ofMinor((string) $row->amount, $currency)];
                $sum = $sums[$key] ?? new TaxReportRow($tax, $row->percent, $kind->isSale(), (bool) $row->is_recoverable, Money::zero($currency), Money::zero($currency));

                $sums[$key] = new TaxReportRow(
                    $sum->tax,
                    $sum->percent,
                    $sum->onSales,
                    $sum->recoverable,
                    $isAdded ? $sum->taxable->plus($taxable) : $sum->taxable->minus($taxable),
                    $isAdded ? $sum->amount->plus($amount) : $sum->amount->minus($amount),
                );
            }
        }

        ksort($sums, SORT_NATURAL);

        return new TaxReport($currency, $from, $to, array_values(array_filter($sums, fn (TaxReportRow $row): bool => ! $row->taxable->isZero() || ! $row->amount->isZero())));
    }

    /**
     * @return iterable<object{kind: string, tax_id: int, percent: string, is_recoverable: int|bool, taxable: int|string, amount: int|string}>
     */
    private function sums(string $column, CarbonImmutable $from, CarbonImmutable $to): iterable
    {
        $documents = (new Document)->getTable();
        $taxes = (new DocumentTax)->getTable();

        /** @var iterable<object{kind: string, tax_id: int, percent: string, is_recoverable: int|bool, taxable: int|string, amount: int|string}> */
        return DocumentTax::query()->toBase()
            ->join($documents, "{$documents}.id", '=', "{$taxes}.document_id")
            ->where("{$documents}.entity_id", $this->entity->id)
            ->whereBetween("{$documents}.{$column}", [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->groupBy('kind', 'tax_id', 'percent', 'is_recoverable')
            ->select('kind', 'tax_id', 'percent', 'is_recoverable')
            ->selectRaw('SUM(base_taxable) as taxable, SUM(base_amount) as amount')
            ->get();
    }
}
