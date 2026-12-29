<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Budgeting\Events;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use MohamedMoussaSoli\Accounting\Budgeting\Models\Budget;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\Account;
use MohamedMoussaSoli\Accounting\Ledger\Models\DimensionValue;
use MohamedMoussaSoli\Accounting\Ledger\Models\JournalEntry;

/**
 * An entry went over a budget that only warns.
 */
final readonly class BudgetOverrun implements ShouldDispatchAfterCommit
{
    /**
     * @param  DimensionValue|null  $value  null when the budget is for the whole account
     * @param  CarbonImmutable  $until  the end of the first period that is over the budget
     */
    public function __construct(
        public Budget $budget,
        public Account $account,
        public ?DimensionValue $value,
        public CarbonImmutable $until,
        public Money $planned,
        public Money $actual,
        public JournalEntry $entry,
    ) {}
}
