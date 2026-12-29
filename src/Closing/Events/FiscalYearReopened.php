<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use MohamedMoussaSoli\Accounting\Ledger\Models\FiscalYear;

final readonly class FiscalYearReopened implements ShouldDispatchAfterCommit
{
    public function __construct(public FiscalYear $year, public string $reason) {}
}
