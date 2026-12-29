<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Currency;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\LoanInstallment;
use MohamedMoussaSoli\Accounting\Finance\Models\LoanMovement;

/**
 * What a loan still owes, and when.
 */
final readonly class LoanState
{
    /**
     * @param  Money  $basePrincipal  the same as it is in the books, in the base currency
     * @param  Money  $accrued  interest in the books that was not paid yet
     * @param  Money  $paidInterest  of the plan as it is now
     * @param  list<LoanDue>  $dues  the installments that are not paid completely, in order
     * @param  list<LoanInstallment>  $plan
     */
    private function __construct(
        public Money $principal,
        public Money $basePrincipal,
        public Money $accrued,
        public Money $baseAccrued,
        public array $dues,
        private Money $paidInterest,
        private array $plan,
    ) {}

    /**
     * @param  iterable<LoanMovement>  $movements  without what was undone
     * @param  list<LoanInstallment>  $plan  in order
     */
    public static function of(iterable $movements, array $plan, Currency $currency, Currency $base): self
    {
        [$zero, $zeroBase] = [Money::zero($currency), Money::zero($base)];
        [$principal, $basePrincipal, $accrued, $baseAccrued, $paidPrincipal, $paidInterest] = [$zero, $zeroBase, $zero, $zeroBase, $zero, $zero];
        $plannedBy = $plan === [] ? 0 : $plan[0]->planned_by;

        foreach ($movements as $movement) {
            $principal = $principal->plus(Money::ofMinor($movement->principal, $currency));
            $basePrincipal = $basePrincipal->plus(Money::ofMinor($movement->base_principal, $base));
            $accrued = $accrued->plus(Money::ofMinor($movement->accrued, $currency));
            $baseAccrued = $baseAccrued->plus(Money::ofMinor($movement->base_accrued, $base));

            // An older plan is over, with everything that was paid of it.
            if ($movement->number > $plannedBy) {
                $paidPrincipal = $paidPrincipal->minus(Money::ofMinor($movement->principal, $currency));
                $paidInterest = $paidInterest->plus(Money::ofMinor($movement->interest, $currency));
            }
        }

        $dues = [];
        [$principalToGo, $interestToGo] = [$paidPrincipal, $paidInterest];

        foreach ($plan as $installment) {
            [$part, $principalToGo] = self::settle(Money::ofMinor($installment->principal, $currency), $principalToGo);
            [$interest, $interestToGo] = self::settle(Money::ofMinor($installment->interest + $installment->carried, $currency), $interestToGo);

            if (! $part->isZero() || ! $interest->isZero()) {
                $dues[] = new LoanDue($installment->starts_on, $installment->due_on, $part, $interest);
            }
        }

        return new self($principal, $basePrincipal, $accrued, $baseAccrued, $dues, $paidInterest, $plan);
    }

    /**
     * Interest of the days before this one that was not paid yet. It is what
     * the books already know, or more.
     */
    public function interestBefore(CarbonImmutable $day): Money
    {
        $owed = $this->paidInterest->negated();

        foreach ($this->plan as $installment) {
            $interest = Money::ofMinor($installment->interest, $owed->currency);
            $days = (int) $installment->starts_on->diffInDays($installment->due_on);
            $passed = max(0, min($days, (int) $installment->starts_on->diffInDays($day)));

            $owed = $owed->plus(Money::ofMinor($installment->carried, $owed->currency))->plus($interest->allocate([$passed, $days - $passed])[0]);
        }

        return $owed->compareTo($this->accrued) > 0 ? $owed : $this->accrued;
    }

    /**
     * Installments that were due before this day.
     */
    public function overdue(CarbonImmutable $day): Money
    {
        return array_reduce(
            array_filter($this->dues, fn (LoanDue $due): bool => $due->dueOn->isBefore($day)),
            fn (Money $sum, LoanDue $due): Money => $sum->plus($due->total()),
            Money::zero($this->principal->currency),
        );
    }

    /**
     * The principal that is due up to and on this day.
     */
    public function principalUntil(CarbonImmutable $day): Money
    {
        return array_reduce(
            array_filter($this->dues, fn (LoanDue $due): bool => ! $due->dueOn->isAfter($day)),
            fn (Money $sum, LoanDue $due): Money => $sum->plus($due->principal),
            Money::zero($this->principal->currency),
        );
    }

    /**
     * @return array{Money, Money} what is left of the amount, and of what pays it
     */
    private static function settle(Money $amount, Money $paid): array
    {
        return $paid->compareTo($amount) >= 0
            ? [Money::zero($amount->currency), $paid->minus($amount)]
            : [$amount->minus($paid), Money::zero($amount->currency)];
    }
}
