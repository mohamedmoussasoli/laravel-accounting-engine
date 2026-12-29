<?php

declare(strict_types=1);

namespace MohamedMoussaSoli\Accounting\Tests;

/**
 * Runs several processes against one database.
 */
abstract class ConcurrencyTestCase extends DatabaseTestCase
{
    protected function setUp(): void
    {
        if (in_array(getenv('DB_CONNECTION'), [false, '', 'sqlite'], true) && ! getenv('DB_DATABASE')) {
            $this->markTestSkipped('Needs a database that several processes can share.');
        }

        parent::setUp();
    }
}
