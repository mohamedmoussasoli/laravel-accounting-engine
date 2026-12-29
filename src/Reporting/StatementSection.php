<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Reporting;

use MohamedMoussaSoli\Accounting\Core\Money\Money;

/**
 * A heading with its accounts, or a subtotal of everything above it.
 */
final readonly class StatementSection
{
    /**
     * @param  array<string, string>  $name  by locale
     * @param  list<StatementRow>  $rows
     */
    public function __construct(
        public string $key,
        public array $name,
        public Money $total,
        public array $rows = [],
        public bool $isSubtotal = false,
    ) {}

    public function displayName(?string $locale = null): string
    {
        return $this->name[$locale ?? app()->getLocale()]
            ?? $this->name[config('app.fallback_locale')]
            ?? array_values($this->name)[0]
            ?? $this->key;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->displayName(),
            'is_subtotal' => $this->isSubtotal,
            'rows' => array_map(fn (StatementRow $row): array => [
                'code' => $row->account->code,
                'name' => $row->account->displayName(),
                'level' => $row->level,
                'is_group' => $row->account->is_group,
                'amount' => $row->amount->amount(),
            ], $this->rows),
            'total' => $this->total->amount(),
        ];
    }
}
