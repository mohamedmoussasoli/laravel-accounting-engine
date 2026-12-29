<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores Y-m-d on every database. Laravel's own date cast writes a time on
 * SQLite, which breaks date comparisons.
 *
 * @implements CastsAttributes<CarbonImmutable, DateTimeInterface|string>
 */
final class AsLedgerDate implements CastsAttributes, SerializesCastableAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : LedgerDate::parse((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : LedgerDate::parse($value)->format('Y-m-d');
    }

    /**
     * Laravel has already turned the value into a date with a time here, so the
     * stored day is used instead.
     */
    public function serialize(Model $model, string $key, mixed $value, array $attributes): string
    {
        return $attributes[$key];
    }
}
