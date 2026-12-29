<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Exceptions;

use RuntimeException;

/**
 * Base class of every error the package raises on purpose.
 */
abstract class AccountingException extends RuntimeException
{
    /**
     * @param  array<string, scalar|null>  $context
     */
    final public function __construct(string $message, private readonly array $context = [])
    {
        parent::__construct($message);
    }

    /**
     * Laravel adds this to the log record.
     *
     * @return array<string, scalar|null>
     */
    public function context(): array
    {
        return $this->context;
    }
}
