<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\AssetMovement;

/**
 * What an asset is worth, in the base currency.
 */
final readonly class AssetValue
{
    /**
     * @param  Money  $surplus  what revaluations left in equity, or below zero in the expenses
     * @param  CarbonImmutable|null  $chargedFrom  the first day of the charges below, or null for the first one it is depreciated
     * @param  list<DepreciationCharge>  $charges  since it last got another value
     */
    private function __construct(
        public Money $cost,
        public Money $depreciation,
        public Money $surplus,
        public int $units,
        public ?CarbonImmutable $chargedFrom,
        public ?CarbonImmutable $depreciatedUntil,
        public array $charges,
    ) {}

    /**
     * @param  iterable<AssetMovement>  $movements  in order, without what was undone
     */
    public static function of(iterable $movements, Currency $base): self
    {
        $value = new self(Money::zero($base), Money::zero($base), Money::zero($base), 0, null, null, []);

        foreach ($movements as $movement) {
            $changes = $movement->kind->changesValue();
            $isCharge = $movement->kind === MovementKind::Depreciation;
            $depreciation = Money::ofMinor($movement->depreciation, $base);

            $value = new self(
                $value->cost->plus(Money::ofMinor($movement->cost, $base)),
                $value->depreciation->plus($depreciation),
                $value->surplus->plus(Money::ofMinor($movement->surplus, $base)),
                $value->units + $movement->units,
                $changes ? $value->depreciatedUntil?->addDay() : $value->chargedFrom,
                $isCharge ? $movement->happened_on : $value->depreciatedUntil,
                match (true) {
                    $changes => [],
                    $isCharge => [...$value->charges, new DepreciationCharge($movement->happened_on, $depreciation)],
                    default => $value->charges,
                },
            );
        }

        return $value;
    }

    public function bookValue(): Money
    {
        return $this->cost->minus($this->depreciation);
    }

    public function after(DepreciationCharge $charge): self
    {
        return new self($this->cost, $this->depreciation->plus($charge->amount), $this->surplus, $this->units, $this->chargedFrom, $charge->day, [...$this->charges, $charge]);
    }

    public function chargedSince(CarbonImmutable $day): Money
    {
        $charges = array_filter($this->charges, fn (DepreciationCharge $charge): bool => ! $charge->day->isBefore($day));

        return array_reduce($charges, fn (Money $sum, DepreciationCharge $charge): Money => $sum->plus($charge->amount), Money::zero($this->cost->currency));
    }
}
