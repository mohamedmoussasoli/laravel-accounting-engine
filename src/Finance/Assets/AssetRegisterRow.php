<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Finance\Assets;

use MohamedMoussaSoli\Accounting\Finance\Models\Asset;

final readonly class AssetRegisterRow
{
    public function __construct(public Asset $asset, public AssetValue $value) {}
}
