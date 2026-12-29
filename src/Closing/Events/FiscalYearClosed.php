<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use MohamedMoussaSoli\Accounting\Core\Money\Money;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;

final readonly class FiscalYearClosed implements ShouldDispatchAfterCommit
{
    /**
     * @param  Money  $profit  below zero for a loss
     */
    public function __construct(public FiscalYear $year, public Money $profit) {}
}
