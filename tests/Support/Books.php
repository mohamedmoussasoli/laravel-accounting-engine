<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use MohamedMoussaSoli\Accounting\EntityAccounting;
use MohamedMoussaSoli\Accounting\Facades\Accounting;

final class Books
{
    /**
     * DB_CONNECTION picks the database; the default is SQLite in memory.
     */
    public static function configureDatabase(Repository $config): void
    {
        $driver = getenv('DB_CONNECTION') ?: 'sqlite';

        Connection::resolverFor('sqlite', fn (mixed ...$arguments): ImmediateSqliteConnection => new ImmediateSqliteConnection(...$arguments));
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', $driver === 'sqlite' ? [
            'driver' => 'sqlite',
            'database' => getenv('DB_DATABASE') ?: ':memory:',
            'foreign_key_constraints' => true,
            'busy_timeout' => 20000,
            // Otherwise a transaction that reads before it writes fails when another process is writing.
            'transaction_mode' => 'IMMEDIATE',
        ] : [
            'driver' => $driver,
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
            'database' => getenv('DB_DATABASE') ?: 'accounting_test',
            'username' => getenv('DB_USERNAME') ?: 'root',
            'password' => getenv('DB_PASSWORD') ?: '',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
            'strict' => true,
        ]);
    }

    public static function salesRule(EntityAccounting $books): void
    {
        $books->rules()->define('issued', [
            'debit' => ['accounts_receivable' => 'gross'],
            'credit' => ['sales_revenue' => 'net', 'vat_output' => 'tax'],
        ]);
    }

    /**
     * An Egyptian company with the general chart and an open 2027.
     */
    public static function open(string $code = 'ACME', string $currency = 'EGP'): EntityAccounting
    {
        $books = Accounting::createEntity($code, "{$code} Trading", $currency);
        $books->applyChart('general');
        $books->periods()->createYear('2027-01-01');

        return $books;
    }
}
