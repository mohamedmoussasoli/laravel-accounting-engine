<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use JsonSerializable;
use MohamedMoussaSoli\Accounting\Exceptions\CurrencyMismatch;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidMoney;
use MohamedMoussaSoli\Accounting\Exceptions\MoneyOverflow;
use Stringable;

/**
 * An exact amount, held as an integer count of the currency's minor unit.
 */
final readonly class Money implements JsonSerializable, Stringable
{
    private function __construct(public int $minor, public Currency $currency) {}

    /**
     * Refuses an amount with more decimals than the currency has.
     *
     * @param  BigNumber|int|string  $amount  a float is rejected: it is not exact
     */
    public static function of(mixed $amount, Currency|string $currency): self
    {
        return self::parse($amount, Currency::of($currency), RoundingMode::Unnecessary);
    }

    /**
     * @param  BigNumber|int|string  $amount
     */
    public static function rounded(mixed $amount, Currency|string $currency, ?RoundingMode $mode = null): self
    {
        return self::parse($amount, Currency::of($currency), $mode ?? config('accounting.rounding'));
    }

    public static function ofMinor(BigInteger|int|string $minor, Currency|string $currency): self
    {
        $minor = BigInteger::of($minor);

        if ($minor->isGreaterThan(PHP_INT_MAX) || $minor->isLessThan(-PHP_INT_MAX)) {
            throw new MoneyOverflow('The amount is too large to be stored.', ['minor' => (string) $minor]);
        }

        return new self($minor->toInt(), Currency::of($currency));
    }

    public static function zero(Currency|string $currency): self
    {
        return new self(0, Currency::of($currency));
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return self::ofMinor(BigInteger::of($this->minor)->plus($other->minor), $this->currency);
    }

    public function minus(self $other): self
    {
        return $this->plus($other->negated());
    }

    public function negated(): self
    {
        return new self(-$this->minor, $this->currency);
    }

    public function abs(): self
    {
        return new self(abs($this->minor), $this->currency);
    }

    /**
     * Splits by ratio without losing or inventing a minor unit: the remainder
     * goes, one unit at a time, to the shares with the largest fractions.
     *
     * @param  non-empty-array<array-key, int|string>  $ratios
     * @return array<array-key, self>
     */
    public function allocate(array $ratios): array
    {
        $weights = array_map(fn (int|string $ratio): BigDecimal => $this->ratio($ratio), $ratios);
        $sum = array_reduce($weights, fn (BigDecimal $carry, BigDecimal $weight) => $carry->plus($weight), BigDecimal::zero());

        if ($sum->isZero()) {
            throw new InvalidMoney('Allocation needs at least one ratio above zero.');
        }

        $total = BigInteger::of($this->minor)->abs();
        $shares = [];
        $fractions = [];
        $left = $total;

        foreach ($weights as $key => $weight) {
            $exact = $weight->multipliedBy($total)->toBigRational()->dividedBy($sum);
            $floor = $exact->toScale(0, RoundingMode::Down)->toBigInteger();
            $shares[$key] = $floor;
            $fractions[$key] = $exact->minus($floor);
            $left = $left->minus($floor);
        }

        uasort($fractions, fn ($a, $b): int => $b->compareTo($a));

        foreach (array_slice(array_keys($fractions), 0, $left->toInt()) as $key) {
            $shares[$key] = $shares[$key]->plus(1);
        }

        return array_map(
            fn (BigInteger $share): self => self::ofMinor($this->isNegative() ? $share->negated() : $share, $this->currency),
            $shares,
        );
    }

    /**
     * @return list<self>
     */
    public function split(int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidMoney('Money can only be split into one part or more.', ['parts' => $parts]);
        }

        return array_values($this->allocate(array_fill(0, $parts, 1)));
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function isPositive(): bool
    {
        return $this->minor > 0;
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    public function compareTo(self $other): int
    {
        $this->assertSameCurrency($other);

        return $this->minor <=> $other->minor;
    }

    public function equals(self $other): bool
    {
        return $this->currency->is($other->currency) && $this->minor === $other->minor;
    }

    public function decimal(): BigDecimal
    {
        return BigDecimal::ofUnscaledValue($this->minor, $this->currency->minorUnits);
    }

    /**
     * The plain amount, such as "1500.00".
     */
    public function amount(): string
    {
        return (string) $this->decimal();
    }

    public function __toString(): string
    {
        return "{$this->amount()} {$this->currency->code}";
    }

    /**
     * @return array{amount: string, currency: string}
     */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount(), 'currency' => $this->currency->code];
    }

    private static function parse(mixed $amount, Currency $currency, RoundingMode $mode): self
    {
        if (! $amount instanceof BigNumber && ! is_int($amount) && ! is_string($amount)) {
            throw new InvalidMoney('Pass the amount as a string, an integer or a BigNumber, not as '.get_debug_type($amount).'.');
        }

        try {
            $decimal = BigNumber::of($amount)->toScale($currency->minorUnits, $mode);
        } catch (MathException $exception) {
            throw new InvalidMoney(
                "[{$amount}] is not a valid {$currency->code} amount: {$exception->getMessage()}",
                ['amount' => (string) $amount, 'currency' => $currency->code],
            );
        }

        return self::ofMinor($decimal->getUnscaledValue(), $currency);
    }

    private function ratio(int|string $ratio): BigDecimal
    {
        try {
            $weight = BigDecimal::of($ratio);
        } catch (MathException) {
            throw new InvalidMoney("[{$ratio}] is not a valid ratio.", ['ratio' => $ratio]);
        }

        if ($weight->isNegative()) {
            throw new InvalidMoney('A ratio cannot be negative.', ['ratio' => $ratio]);
        }

        return $weight;
    }

    private function assertSameCurrency(self $other): void
    {
        if (! $this->currency->is($other->currency)) {
            throw new CurrencyMismatch(
                "Cannot combine {$this->currency->code} with {$other->currency->code}.",
                ['expected' => $this->currency->code, 'actual' => $other->currency->code],
            );
        }
    }
}
