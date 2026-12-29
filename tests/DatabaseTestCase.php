<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Migrations\Migrator;
use MohamedMoussaSoli\Accounting\AccountingServiceProvider;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use Orchestra\Testbench\TestCase;

/**
 * Commits for real instead of rolling every test back.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AccountingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        Books::configureDatabase($app->make(Repository::class));
        $app->afterResolving('migrator', fn (Migrator $migrator) => $migrator->path(__DIR__.'/Support/migrations'));
    }
}
