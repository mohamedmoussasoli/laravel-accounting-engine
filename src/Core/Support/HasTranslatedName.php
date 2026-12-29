<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Support;

use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Names are stored per locale. A plain string is taken as the current locale.
 */
trait HasTranslatedName
{
    /**
     * @return Attribute<array<string, string>, array<string, string>|string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn (string $value): array => json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            set: fn (array|string $value): string => json_encode(
                is_array($value) ? $value : [app()->getLocale() => $value],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            ),
        );
    }

    /**
     * Falls back to the application's fallback locale, then to any translation.
     */
    public function displayName(?string $locale = null): string
    {
        $names = $this->name;

        return $names[$locale ?? app()->getLocale()]
            ?? $names[config('app.fallback_locale')]
            ?? array_values($names)[0]
            ?? '';
    }
}
