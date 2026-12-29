<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use MohamedMoussaSoli\Accounting\Ledger\Enums\PeriodStatus;
use MohamedMoussaSoli\Accounting\Ledger\Models\Period;

final readonly class PeriodStatusChanged implements ShouldDispatchAfterCommit
{
    public function __construct(public Period $period, public PeriodStatus $from) {}
}
