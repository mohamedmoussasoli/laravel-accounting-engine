<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Banking;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Core\Support\LedgerDate;

/**
 * One line of a bank statement that is about to be imported.
 */
final readonly class StatementRow
{
    public CarbonImmutable $date;

    /**
     * @param  Money  $amount  above zero for money in, below zero for money out
     */
    public function __construct(
        DateTimeInterface|string $date,
        public Money $amount,
        public ?string $description = null,
        public ?string $reference = null,
    ) {
        $this->date = LedgerDate::parse($date);
    }
}
