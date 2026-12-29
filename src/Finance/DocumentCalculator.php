<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidDocument;
use MohamedMoussaSoli\Accounting\Finance\Tax\AppliedTax;
use MohamedMoussaSoli\Accounting\Finance\Tax\TaxCalculator;
use MohamedMoussaSoli\Accounting\Finance\Tax\Taxes;

/**
 * Works out the amounts of a document: prices, then discounts, then taxes.
 */
final readonly class DocumentCalculator
{
    public function __construct(private Taxes $taxes) {}

    public function calculate(DocumentRequest $request): CalculatedDocument
    {
        if ($request->lines === []) {
            throw new InvalidDocument('A document needs a line.');
        }

        $prices = array_map(fn (DocumentLineInput $line): Money => $this->price($line, $request->currency), $request->lines);
        $amounts = array_map(fn (Money $price, DocumentLineInput $line): Money => $price->minus($this->discount($line->discount, $price)), $prices, $request->lines);
        $amounts = $this->shareDiscount($request->discount, $amounts);

        $applied = array_map(fn (DocumentLineInput $line): array => $this->taxes->apply($line->taxes, $request->kind->isSale(), $request->date), $request->lines);

        $taxed = (new TaxCalculator(config('accounting.rounding'), config('accounting.finance.taxes.rounding') === 'document'))
            ->calculate(array_map(fn (Money $amount, array $taxes): array => [$amount, $taxes], $amounts, $applied), $request->pricesIncludeTax);

        $lines = [];
        $taxes = [];
        $net = $tax = Money::zero($request->currency);

        foreach ($request->lines as $index => $input) {
            $lines[] = new CalculatedLine($input, $prices[$index]->minus($amounts[$index]), $taxed[$index]);
            $net = $net->plus($taxed[$index]->net);
            $tax = $tax->plus($taxed[$index]->tax());

            foreach ($applied[$index] as $one) {
                $taxes[$one->tax->id] = $this->sum($taxes[$one->tax->id] ?? null, $one, $taxed[$index]->taxes[$one->tax->id]);
            }
        }

        $total = $net->plus($tax);

        if (! $total->isPositive()) {
            throw new InvalidDocument("The total of a document must be above zero, [{$total}] given.");
        }

        return new CalculatedDocument($lines, $taxes, $net, $tax, $total);
    }

    /**
     * @param  array{applied: AppliedTax, taxable: Money, amount: Money}|null  $sum
     * @param  array{base: Money, amount: Money}  $next
     * @return array{applied: AppliedTax, taxable: Money, amount: Money}
     */
    private function sum(?array $sum, AppliedTax $applied, array $next): array
    {
        return [
            'applied' => $applied,
            'taxable' => $sum === null ? $next['base'] : $sum['taxable']->plus($next['base']),
            'amount' => $sum === null ? $next['amount'] : $sum['amount']->plus($next['amount']),
        ];
    }

    private function price(DocumentLineInput $line, Currency $currency): Money
    {
        $price = $this->decimal($line->unitPrice, 'price');
        $quantity = $this->decimal($line->quantity, 'quantity');

        if ($price->isNegative() || ! $quantity->isPositive()) {
            throw new InvalidDocument(
                "Line [{$line->description}] needs a quantity above zero and a price that is not negative. Use a discount or a credit note to lower an amount.",
                ['line' => $line->description, 'price' => $line->unitPrice, 'quantity' => $line->quantity],
            );
        }

        return Money::rounded($price->multipliedBy($quantity), $currency);
    }

    /**
     * @param  non-empty-list<Money>  $amounts
     * @return non-empty-list<Money>
     */
    private function shareDiscount(Money|string|null $discount, array $amounts): array
    {
        $total = array_reduce($amounts, fn (Money $sum, Money $amount): Money => $sum->plus($amount), Money::zero($amounts[0]->currency));
        $discount = $this->discount($discount, $total);

        if ($discount->isZero()) {
            return $amounts;
        }

        $shares = $discount->allocate(array_map(fn (Money $amount): int => $amount->minor, $amounts));

        return array_map(fn (Money $amount, Money $share): Money => $amount->minus($share), $amounts, $shares);
    }

    private function discount(Money|string|null $discount, Money $from): Money
    {
        $amount = match (true) {
            $discount === null => Money::zero($from->currency),
            $discount instanceof Money => $discount,
            str_ends_with($discount, '%') => $this->percentage(substr($discount, 0, -1), $from),
            default => throw new InvalidDocument("A discount is an amount of money or a percentage such as \"10%\", [{$discount}] given."),
        };

        if (! $amount->currency->is($from->currency)) {
            throw new CurrencyMismatch("The discount must be in {$from->currency->code}.", ['expected' => $from->currency->code, 'actual' => $amount->currency->code]);
        }

        if ($amount->isNegative() || $amount->compareTo($from) > 0) {
            throw new InvalidDocument("A discount must be between zero and {$from}, [{$amount}] given.");
        }

        return $amount;
    }

    private function percentage(string $percent, Money $from): Money
    {
        $value = $this->decimal($percent, 'discount');

        if ($value->isNegative() || $value->isGreaterThan(100)) {
            throw new InvalidDocument("A discount must be between zero and 100%, [{$percent}%] given.");
        }

        return Money::rounded($from->decimal()->multipliedBy($value)->dividedByExact(100), $from->currency);
    }

    private function decimal(string $value, string $what): BigDecimal
    {
        try {
            $decimal = BigDecimal::of($value);
        } catch (MathException) {
            throw new InvalidDocument("[{$value}] is not a valid {$what}.", [$what => $value]);
        }

        // As much as the column for it can hold.
        return strlen((string) $decimal) > 40 ? throw new InvalidDocument("The {$what} [{$value}] is too long.", [$what => $value]) : $decimal;
    }
}
