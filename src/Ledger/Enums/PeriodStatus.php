<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Ledger\Enums;

enum PeriodStatus: string
{
    case Future = 'future';
    case Open = 'open';
    case SoftClosed = 'soft_closed';
    case Closed = 'closed';

    /**
     * A closed period can only be reopened, never moved back to soft closed.
     */
    public function canBecome(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Future => [self::Open],
            self::Open => [self::SoftClosed, self::Closed],
            self::SoftClosed => [self::Open, self::Closed],
            self::Closed => [self::Open],
        }, true);
    }

    public function accepts(bool $allowSoftClosed = false): bool
    {
        return $this === self::Open || ($allowSoftClosed && $this === self::SoftClosed);
    }
}
