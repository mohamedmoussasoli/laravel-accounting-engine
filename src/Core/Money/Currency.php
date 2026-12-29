<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Money;

use MohamedMoussaSoli\Accounting\Exceptions\InvalidCurrency;
use Stringable;

final readonly class Currency implements Stringable
{
    public const int MAX_MINOR_UNITS = 8;

    /** @var int<0, 8> */
    public int $minorUnits;

    public function __construct(public string $code, int $minorUnits)
    {
        if (preg_match('/^[A-Z][A-Z0-9]{2,9}$/D', $code) !== 1) {
            throw new InvalidCurrency("[{$code}] is not a valid currency code.", ['currency' => $code]);
        }

        if ($minorUnits < 0 || $minorUnits > self::MAX_MINOR_UNITS) {
            throw new InvalidCurrency(
                "Currency [{$code}] must have between 0 and ".self::MAX_MINOR_UNITS.' decimals.',
                ['currency' => $code, 'minor_units' => $minorUnits],
            );
        }

        $this->minorUnits = $minorUnits;
    }

    public static function of(self|string $currency): self
    {
        return $currency instanceof self ? $currency : app(CurrencyRepository::class)->get($currency);
    }

    public function is(self $other): bool
    {
        return $this->code === $other->code;
    }

    public function __toString(): string
    {
        return $this->code;
    }
}
