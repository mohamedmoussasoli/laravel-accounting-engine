<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Loans;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Finance\Models\Loan;

/**
 * One loan, in its own currency.
 */
final readonly class LoanReportRow
{
    public function __construct(public Loan $loan, public LoanState $state, private CarbonImmutable $on) {}

    /**
     * What should have been paid before that day.
     */
    public function overdue(): Money
    {
        return $this->state->overdue($this->on);
    }

    /**
     * The principal that is due within a year, which a balance sheet shows
     * apart from the rest.
     */
    public function current(): Money
    {
        return $this->state->principalUntil($this->on->addYearNoOverflow());
    }

    public function nextDueOn(): ?CarbonImmutable
    {
        return ($this->state->dues[0] ?? null)?->dueOn;
    }
}
