<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests\Support;

use Illuminate\Database\SQLiteConnection;

/**
 * Laravel ignores transaction_mode before PHP 8.4. This takes the write lock
 * when the transaction starts there too, as BEGIN IMMEDIATE does.
 */
final class ImmediateSqliteConnection extends SQLiteConnection
{
    protected function executeBeginTransactionStatement(): void
    {
        parent::executeBeginTransactionStatement();

        if (PHP_VERSION_ID < 80400) {
            $this->getPdo()->exec('PRAGMA user_version = 0');
        }
    }
}
