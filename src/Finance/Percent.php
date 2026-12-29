<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

final class Percent
{
    private const int MAX_LENGTH = 30;

    /**
     * Whether the text is a number in these limits: "14" is fourteen percent.
     */
    public static function isBetween(string $percent, int $lowest, int $highest, bool $orLowest = true): bool
    {
        try {
            $value = BigDecimal::of($percent);
        } catch (MathException) {
            return false;
        }

        return mb_strlen($percent) <= self::MAX_LENGTH
            && ! $value->isGreaterThan($highest)
            && ($orLowest ? ! $value->isLessThan($lowest) : $value->isGreaterThan($lowest));
    }
}
