<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Posting;

use Brick\Math\BigInteger;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Rates\ExchangeRate;
use MohamedMoussaSoli\Accounting\Exceptions\UnbalancedEntry;
use MohamedMoussaSoli\Accounting\Ledger\AccountRoles;
use MohamedMoussaSoli\Accounting\Ledger\Enums\EntryType;
use MohamedMoussaSoli\Accounting\Ledger\Enums\Side;

/**
 * Checks that debits equal credits, and settles what rounding left over.
 */
final readonly class EntryBalancer
{
    public function __construct(private AccountRoles $roles) {}

    /**
     * An entry in one currency must balance exactly in it, unless it closes
     * accounts that hold whatever was left in that currency. In the base currency
     * every converted line may be off by half a minor unit, so a difference
     * within that sum is posted, visibly, to the rounding account. Anything
     * larger is a mistake.
     *
     * @return list<PreparedLine> the lines, plus a rounding line when needed
     */
    public function balance(PreparedEntry $entry): array
    {
        $lines = $entry->lines;
        $currencies = array_unique(array_map(fn (PreparedLine $line): string => $line->money->currency->code, $lines));

        if (count($currencies) === 1 && $entry->type !== EntryType::Closing) {
            $difference = $this->difference($lines, fn (PreparedLine $line): Money => $line->money);

            if (! $difference->isZero()) {
                throw $this->unbalanced($difference);
            }
        }

        $difference = $this->difference($lines, fn (PreparedLine $line): Money => $line->base);

        if ($difference->isZero()) {
            return $lines;
        }

        $converted = count(array_filter($lines, fn (PreparedLine $line): bool => $line->isConverted));

        if ($difference->abs()->minor > intdiv($converted, 2)) {
            throw $this->unbalanced($difference);
        }

        $rate = ExchangeRate::identity($difference->currency, $entry->date);

        return [...$lines, new PreparedLine(
            side: $difference->isPositive() ? Side::Credit : Side::Debit,
            account: $this->roles->resolve(AccountRoles::FX_ROUNDING),
            money: $difference->abs(),
            base: $difference->abs(),
            rate: $rate->toDecimal(),
            rateDate: $rate->date->format('Y-m-d'),
            rateSource: 'rounding',
            isConverted: false,
        )];
    }

    /**
     * Debits minus credits.
     *
     * @param  list<PreparedLine>  $lines
     * @param  callable(PreparedLine): Money  $amount
     */
    private function difference(array $lines, callable $amount): Money
    {
        $sum = BigInteger::zero();

        foreach ($lines as $line) {
            $minor = $amount($line)->minor;
            $sum = $line->side === Side::Debit ? $sum->plus($minor) : $sum->minus($minor);
        }

        return Money::ofMinor($sum, $amount($lines[0])->currency);
    }

    private function unbalanced(Money $difference): UnbalancedEntry
    {
        $side = $difference->isPositive() ? 'Debits' : 'Credits';

        return new UnbalancedEntry(
            "The entry does not balance. {$side} are higher by {$difference->abs()}.",
            ['difference' => (string) $difference],
        );
    }
}
