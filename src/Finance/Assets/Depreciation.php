<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Closing\Spread;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\Asset;

/**
 * Works out what every month costs. It always spreads what is left over the
 * life that is left, so a new value or a longer life needs nothing special, and
 * the last month ends exactly at the residual value.
 */
final readonly class Depreciation
{
    /**
     * The next month that costs something, or null when none has ended by then.
     *
     * @param  bool  $broken  also counts the days of a month that has not ended, for an asset that is depreciated by the day
     */
    public static function next(Asset $asset, AssetValue $value, CarbonImmutable $until, bool $broken = false): ?DepreciationCharge
    {
        $left = self::left($asset, $value);

        if ($asset->ends_on === null || ! $left->isPositive()) {
            return null;
        }

        $from = self::nextDay($asset, $value);
        $charge = null;

        while ($charge === null && ! $from->isAfter($asset->ends_on)) {
            $day = $from->endOfMonth()->startOfDay()->min($asset->ends_on);

            if ($day->isAfter($until)) {
                if (! $broken || $asset->spread === Spread::Monthly || $from->isAfter($until)) {
                    return null;
                }

                $day = $until;
            }

            $amount = self::amount($asset, $value, $left, $from, $day);

            // A tiny amount may not be enough for every month.
            $charge = $amount->isPositive() ? new DepreciationCharge($day, $amount) : null;
            $from = $day->addDay();
        }

        return $charge;
    }

    /**
     * Whether no day is left that could be charged for anything.
     */
    public static function isOver(Asset $asset, AssetValue $value): bool
    {
        return $asset->ends_on !== null && self::nextDay($asset, $value)->isAfter($asset->ends_on);
    }

    /**
     * What is still to be depreciated.
     */
    public static function left(Asset $asset, AssetValue $value): Money
    {
        return $value->bookValue()->minus(Money::ofMinor($asset->residual, $value->cost->currency));
    }

    public static function nextDay(Asset $asset, AssetValue $value): CarbonImmutable
    {
        return $value->depreciatedUntil === null ? $asset->starts_on : $asset->starts_on->max($value->depreciatedUntil->addDay());
    }

    private static function amount(Asset $asset, AssetValue $value, Money $left, CarbonImmutable $from, CarbonImmutable $day): Money
    {
        /** @var CarbonImmutable $end */
        $end = $asset->ends_on;
        $part = self::weight($asset->spread, $from, $day);
        $even = $left->allocate([$part, self::weight($asset->spread, $from, $end) - $part])[0];

        if ($asset->method === DepreciationMethod::StraightLine) {
            return $even;
        }

        $declining = self::declining($asset, $value, $from, $day);

        // The even amount never goes past what is left, but a percentage can.
        return match (true) {
            $declining->compareTo($even) <= 0 => $even,
            $declining->compareTo($left) > 0 => $left,
            default => $declining,
        };
    }

    /**
     * Every year, counted from the last time the asset got another value,
     * takes the percentage of what it started with.
     */
    private static function declining(Asset $asset, AssetValue $value, CarbonImmutable $from, CarbonImmutable $day): Money
    {
        $first = $value->chargedFrom === null ? $asset->starts_on : $asset->starts_on->max($value->chargedFrom);
        $year = $first->startOfMonth();

        while (! $year->addYear()->isAfter($from)) {
            $year = $year->addYear();
        }

        $start = $asset->spread === Spread::Monthly ? $year : $year->max($first);
        $charged = $value->chargedSince($start);
        $share = BigDecimal::of((string) $asset->percent)->toBigRational()
            ->multipliedBy(self::weight($asset->spread, $start, $day))
            ->dividedBy(100 * self::weight($asset->spread, $year, $year->addYear()->subDay()));

        return Money::rounded($share->multipliedBy($value->bookValue()->plus($charged)->decimal()), $value->cost->currency)->minus($charged);
    }

    /**
     * Months or days, both ends included.
     */
    private static function weight(Spread $spread, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return $spread === Spread::Daily
            ? (int) $from->diffInDays($to) + 1
            : ($to->year - $from->year) * 12 + $to->month - $from->month + 1;
    }
}
