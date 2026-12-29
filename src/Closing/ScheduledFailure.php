<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Closing;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Models\Model;
use MohamedMoussaSoli\Accounting\Exceptions\AccountingException;

/**
 * A day that could not be posted. It is tried again on the next run.
 */
final readonly class ScheduledFailure
{
    /**
     * @param  Model  $source  what was due: a recurring entry, a deferral, an asset or a loan
     */
    public function __construct(public Model $source, public CarbonImmutable $day, public AccountingException $reason) {}
}
