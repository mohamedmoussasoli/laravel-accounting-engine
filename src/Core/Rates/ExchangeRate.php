<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Rates;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidExchangeRate;

/**
 * How much of one currency a single unit of another is worth, held as an exact
 * fraction so that inverting and chaining rates loses nothing.
 */
final readonly class ExchangeRate
{
    public const int MAX_DECIMALS = 18;

    /** Marks a rate that was worked out from two given amounts. */
    public const string SOURCE_AMOUNT = 'amount';

    private function __construct(
        public Currency $from,
        public Currency $to,
        private BigRational $value,
        public CarbonImmutable $date,
        public string $source,
    ) {}

    /**
     * @param  BigNumber|int|string  $rate  a float is rejected: it is not exact
     */
    public static function of(
        Currency|string $from,
        Currency|string $to,
        mixed $rate,
        DateTimeInterface|string $date,
        string $source = 'manual',
    ): self {
        if (! $rate instanceof BigNumber && ! is_int($rate) && ! is_string($rate)) {
            throw new InvalidExchangeRate('Pass the rate as a string, an integer or a BigNumber, not as '.get_debug_type($rate).'.');
        }

        try {
            $decimal = BigNumber::of($rate)->toScale(self::MAX_DECIMALS);
        } catch (MathException $exception) {
            throw new InvalidExchangeRate("[{$rate}] is not a valid rate: {$exception->getMessage()}", ['rate' => (string) $rate]);
        }

        if ($decimal->isNegativeOrZero() || $decimal->isGreaterThanOrEqualTo(BigDecimal::of(10)->power(self::MAX_DECIMALS))) {
            throw new InvalidExchangeRate("The rate [{$rate}] is out of range.", ['rate' => (string) $rate]);
        }

        return new self(Currency::of($from), Currency::of($to), $decimal->toBigRational(), LedgerDate::parse($date), $source);
    }

    public static function identity(Currency $currency, CarbonImmutable $date): self
    {
        return new self($currency, $currency, BigRational::one(), $date, 'identity');
    }

    /**
     * The rate implied by two amounts that are known to be equal in value. It
     * is zero when one of them is, which only describes a line: it converts
     * nothing.
     */
    public static function implied(Money $amount, Money $value, CarbonImmutable $date): self
    {
        return new self(
            $amount->currency,
            $value->currency,
            $amount->isZero() ? BigRational::zero() : $value->abs()->decimal()->toBigRational()->dividedBy($amount->abs()->decimal()),
            $date,
            self::SOURCE_AMOUNT,
        );
    }

    public function convert(Money $money): Money
    {
        if (! $money->currency->is($this->from)) {
            throw new CurrencyMismatch(
                "A {$this->from->code} rate cannot convert {$money->currency->code}.",
                ['expected' => $this->from->code, 'actual' => $money->currency->code],
            );
        }

        return Money::rounded($this->value->multipliedBy($money->decimal()), $this->to);
    }

    public function inverse(): self
    {
        return new self($this->to, $this->from, $this->value->reciprocal(), $this->date, "inverse:{$this->source}");
    }

    /**
     * Continues to a third currency. The result is as old as its oldest part.
     */
    public function through(self $next): self
    {
        if (! $this->to->is($next->from)) {
            throw new CurrencyMismatch(
                "A rate to {$this->to->code} cannot continue with a rate from {$next->from->code}.",
                ['expected' => $this->to->code, 'actual' => $next->from->code],
            );
        }

        return new self(
            $this->from,
            $next->to,
            $this->value->multipliedBy($next->value),
            $this->date->min($next->date),
            "cross:{$this->to->code}",
        );
    }

    /**
     * For display and storage. Conversions always use the exact fraction.
     */
    public function toDecimal(): string
    {
        return (string) $this->value->toScale(self::MAX_DECIMALS, RoundingMode::HalfUp)->strippedOfTrailingZeros();
    }
}
