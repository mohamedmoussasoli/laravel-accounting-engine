<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;

final readonly class TrialBalanceRow
{
    /**
     * @param  Money  $opening  debits minus credits before the first day
     * @param  Money  $closing  debits minus credits at the end of the last day
     */
    public function __construct(
        public Account $account,
        public int $level,
        public Money $opening,
        public Money $debit,
        public Money $credit,
        public Money $closing,
    ) {}

    public function isZero(): bool
    {
        return $this->opening->isZero() && $this->debit->isZero() && $this->credit->isZero();
    }

    /**
     * @return array{Money, Money, Money, Money, Money, Money} opening, movement and closing, each as debit and credit
     */
    public function columns(): array
    {
        return [
            ...self::sides($this->opening),
            $this->debit,
            $this->credit,
            ...self::sides($this->closing),
        ];
    }

    /**
     * @return array{Money, Money}
     */
    private static function sides(Money $net): array
    {
        $zero = Money::zero($net->currency);

        return $net->isNegative() ? [$zero, $net->negated()] : [$net, $zero];
    }
}
