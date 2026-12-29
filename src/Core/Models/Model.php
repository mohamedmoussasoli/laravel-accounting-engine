<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Core\Models;

use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Str;

abstract class Model extends Eloquent
{
    protected $guarded = [];

    /**
     * @param  array<string, mixed>  $attributes
     */
    final public function __construct(array $attributes = [])
    {
        $this->table = config('accounting.table_prefix').$this->table;

        parent::__construct($attributes);
    }

    /**
     * Stored instead of the class name, and known to Laravel even when the
     * host application enforces a morph map. The provider registers them.
     */
    public function getMorphClass(): string
    {
        return self::morphAlias(static::class);
    }

    /**
     * @param  class-string<self>  $model
     */
    final public static function morphAlias(string $model): string
    {
        return 'accounting.'.Str::snake(class_basename($model));
    }
}
