<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;
use MohamedMoussaSoli\Accounting\Exceptions\InvalidLoan;
use MohamedMoussaSoli\Accounting\Finance\Percent;

/**
 * How a loan is paid back.
 *
 * A period of whole months costs that many twelfths of the yearly rate. Any
 * other period, such as a first one that is shorter, counts its days over 365.
 * When the lender counts in another way, take over their plan with custom().
 */
final readonly class LoanTerms
{
    private const int MAX_INSTALLMENTS = 600;

    private const int SCALE = 30;

    /**
     * @param  list<array{CarbonImmutable, Money, Money}>  $given
     */
    private function __construct(
        public LoanMethod $method,
        public ?string $percent,
        public int $installments,
        public int $every,
        public ?CarbonImmutable $firstDueOn,
        public array $given = [],
    ) {}

    /**
     * Installments of the same amount.
     *
     * @param  string  $percent  a year
     * @param  int  $every  months between two installments
     * @param  DateTimeInterface|string|null  $firstDueOn  instead of one such period after the start
     */
    public static function annuity(string $percent, int $installments, int $every = 1, DateTimeInterface|string|null $firstDueOn = null): self
    {
        return self::regular(LoanMethod::Annuity, $percent, $installments, $every, $firstDueOn);
    }

    /**
     * The same principal every time, with interest on what is left.
     *
     * @param  string  $percent  a year
     * @param  int  $every  months between two installments
     * @param  DateTimeInterface|string|null  $firstDueOn  instead of one such period after the start
     */
    public static function equalPrincipal(string $percent, int $installments, int $every = 1, DateTimeInterface|string|null $firstDueOn = null): self
    {
        return self::regular(LoanMethod::EqualPrincipal, $percent, $installments, $every, $firstDueOn);
    }

    /**
     * Interest on the way, and the whole principal with the last installment.
     *
     * @param  string  $percent  a year
     * @param  int  $every  months between two installments
     * @param  DateTimeInterface|string|null  $firstDueOn  instead of one such period after the start
     */
    public static function bullet(string $percent, int $installments = 1, int $every = 1, DateTimeInterface|string|null $firstDueOn = null): self
    {
        return self::regular(LoanMethod::Bullet, $percent, $installments, $every, $firstDueOn);
    }

    /**
     * The same principal every time, with interest on the whole amount.
     *
     * @param  string  $percent  a year
     * @param  int  $every  months between two installments
     * @param  DateTimeInterface|string|null  $firstDueOn  instead of one such period after the start
     */
    public static function flat(string $percent, int $installments, int $every = 1, DateTimeInterface|string|null $firstDueOn = null): self
    {
        return self::regular(LoanMethod::Flat, $percent, $installments, $every, $firstDueOn);
    }

    /**
     * The plan of the lender: when, how much principal and how much interest.
     *
     * @param  list<array{DateTimeInterface|string, Money, Money}>  $installments
     */
    public static function custom(array $installments): self
    {
        $given = array_map(fn (array $row): array => [LedgerDate::parse($row[0]), $row[1], $row[2]], $installments);

        return new self(LoanMethod::Custom, null, count($given), 1, null, $given);
    }

    /**
     * The same terms again, as they were stored.
     *
     * @internal
     */
    public static function again(LoanMethod $method, ?string $percent, int $every): self
    {
        return new self($method, $percent, 1, $every, null);
    }

    /**
     * @return non-empty-list<PlannedInstallment>
     */
    public function plan(Money $principal, CarbonImmutable $start): array
    {
        $first = $this->firstDueOn ?? $start->addMonthsNoOverflow($this->every);

        $problem = match (true) {
            $this->installments < 1 || $this->installments > self::MAX_INSTALLMENTS => 'it needs 1 to '.self::MAX_INSTALLMENTS.' installments',
            $this->every < 1 || $this->every > 12 => 'there must be 1 to 12 months between two installments',
            $this->method !== LoanMethod::Custom && ! Percent::isBetween((string) $this->percent, 0, 1000) => 'the interest must be 0 to 1000 percent a year',
            $this->method !== LoanMethod::Custom && ! $first->isAfter($start) => 'the first installment must be due after the loan starts',
            default => $this->problemOfGiven($principal, $start),
        };

        if ($problem !== null) {
            throw new InvalidLoan("The loan cannot be planned: {$problem}.");
        }

        if ($this->method === LoanMethod::Custom) {
            $plan = [];

            foreach ($this->given as [$day, $part, $interest]) {
                $plan[] = new PlannedInstallment($start, $day, $part, $interest);
                $start = $day;
            }

            /** @var non-empty-list<PlannedInstallment> */
            return $plan;
        }

        // Counted from the first day every time, so that the 31st comes back
        // after a shorter month.
        return $this->spread($principal, $start, array_map(fn (int $index): CarbonImmutable => $first->addMonthsNoOverflow($index * $this->every), range(0, $this->installments - 1)));
    }

    /**
     * @param  non-empty-list<CarbonImmutable>  $days
     * @return non-empty-list<PlannedInstallment>
     */
    public function spread(Money $principal, CarbonImmutable $start, array $days): array
    {
        $starts = [$start, ...array_slice($days, 0, -1)];
        $rates = array_map($this->rate(...), $starts, $days);
        $equal = $principal->split(count($days));
        $payment = $this->method === LoanMethod::Annuity ? $this->payment($principal, $rates) : null;
        $left = $principal;
        $plan = [];

        foreach ($days as $index => $day) {
            $interest = Money::rounded($rates[$index]->multipliedBy(($this->method === LoanMethod::Flat ? $principal : $left)->decimal()), $principal->currency);
            $isLast = $index === count($days) - 1;

            $part = match (true) {
                $isLast => $left,
                $this->method === LoanMethod::Bullet => Money::zero($principal->currency),
                // A long first period can cost more than one installment.
                $payment !== null => $payment->compareTo($interest) > 0 ? $payment->minus($interest) : Money::zero($principal->currency),
                default => $equal[$index],
            };

            $plan[] = new PlannedInstallment($starts[$index], $day, $part, $interest);
            $left = $left->minus($part);
        }

        return $plan;
    }

    private static function regular(LoanMethod $method, string $percent, int $installments, int $every, DateTimeInterface|string|null $firstDueOn): self
    {
        return new self($method, $percent, $installments, $every, $firstDueOn === null ? null : LedgerDate::parse($firstDueOn));
    }

    /**
     * What one period costs, as a share of the principal.
     */
    private function rate(CarbonImmutable $from, CarbonImmutable $to): BigRational
    {
        $isWhole = $from->addMonthsNoOverflow($this->every)->equalTo($to) || $to->subMonthsNoOverflow($this->every)->equalTo($from);
        $yearly = BigDecimal::of((string) $this->percent)->toBigRational()->dividedBy(100);

        return $isWhole
            ? $yearly->multipliedBy($this->every)->dividedBy(12)
            : $yearly->multipliedBy((int) $from->diffInDays($to))->dividedBy(365);
    }

    /**
     * The amount that pays back everything when it is paid every time.
     *
     * @param  non-empty-list<BigRational>  $rates
     */
    private function payment(Money $principal, array $rates): Money
    {
        $worth = BigDecimal::one();
        $sum = BigDecimal::zero();

        foreach ($rates as $rate) {
            $worth = $worth->toBigRational()->dividedBy($rate->plus(1))->toScale(self::SCALE, RoundingMode::HalfUp);
            $sum = $sum->plus($worth);
        }

        return Money::rounded($principal->decimal()->toBigRational()->dividedBy($sum), $principal->currency);
    }

    private function problemOfGiven(Money $principal, CarbonImmutable $start): ?string
    {
        $sum = Money::zero($principal->currency);

        foreach ($this->given as [$day, $part, $interest]) {
            if (! $day->isAfter($start)) {
                return 'every installment must be due after the one before it';
            }

            if (! $part->currency->is($principal->currency) || ! $interest->currency->is($principal->currency) || $part->isNegative() || $interest->isNegative()) {
                return "every amount must be in {$principal->currency->code} and not negative";
            }

            [$sum, $start] = [$sum->plus($part), $day];
        }

        return $this->method !== LoanMethod::Custom || $sum->equals($principal) ? null : "the installments pay back {$sum} of {$principal}";
    }
}
