<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

enum MovementKind: string
{
    case Addition = 'addition';
    case Depreciation = 'depreciation';
    case Revaluation = 'revaluation';
    case Disposal = 'disposal';

    /**
     * Whether the depreciation starts again from the new value.
     */
    public function changesValue(): bool
    {
        return $this === self::Addition || $this === self::Revaluation;
    }
}
