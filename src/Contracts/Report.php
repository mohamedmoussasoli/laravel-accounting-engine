<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Contracts;

use JsonSerializable;

interface Report extends JsonSerializable
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;

    public function toCsv(): string;
}
