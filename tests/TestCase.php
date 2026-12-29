<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MohamedMoussaSoli\Accounting\AccountingServiceProvider;
use MohamedMoussaSoli\Accounting\Tests\Support\Books;
use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Model::shouldBeStrict();
    }

    protected function getPackageProviders($app): array
    {
        return [AccountingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // The install command publishes its config: every process gets its own folder for that.
        $app->useConfigPath(sys_get_temp_dir().'/accounting-tests-'.getmypid());
        Books::configureDatabase($app->make(Repository::class));
    }

    /**
     * Not loadMigrationsFrom(): Testbench would then build the tables again
     * for every other test, which takes minutes on MySQL.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->app?->make('migrator')->path(__DIR__.'/Support/migrations');
    }
}
