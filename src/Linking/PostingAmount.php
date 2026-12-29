<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Linking;

use Carbon\CarbonImmutable;
use MohamedMoussaSoli\Accounting\Core\Money\Money;

final readonly class PostingAmount
{
    /**
     * @param  array<string, string>  $context
     * @param  array<string, string|array<string, int|string>>  $dimensions
     */
    public function __construct(
        public Money $money,
        public ?string $description = null,
        public array $context = [],
        public array $dimensions = [],
        public ?CarbonImmutable $dueOn = null,
    ) {}
}
