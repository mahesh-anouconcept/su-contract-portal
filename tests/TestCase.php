<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before any trait setup, including RefreshDatabase wiping the database.
     * Asks the live database server which database it really is, so no setting
     * (DB_URL, connect_via_*, exported variables) can redirect the wipe. *_test databases only.
     * (The server address is not checked: in CI the database runs in a container with its own address.)
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $connection = $app['db']->connection();

        // A read/write, direct or pooled split could send the wipe somewhere the check below never looked.
        // Checked on the raw config: Laravel strips read/write from the resolved connection config.
        $raw = (array) $app['config']->get('database.connections.'.$connection->getName());
        foreach (['read', 'write', 'direct', 'pooled'] as $split) {
            if (array_key_exists($split, $raw)) {
                throw new RuntimeException("Refusing to run tests: the test connection must not define a [{$split}] connection.");
            }
        }

        // Ask the writer (the PDO that runs the wipe), not a read replica.
        // The server's own answer is the database the wipe will hit. Live and staging databases never end in _test.
        $database = (string) $connection->selectOne('select current_database() as db', [], false)->db;

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to run tests on database [{$database}]: tests only run on a *_test database.");
        }

        return $app;
    }
}
