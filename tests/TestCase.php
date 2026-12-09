<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before any trait setup, including RefreshDatabase wiping the database.
     * Checks the connection as Laravel finally resolves it (after DB_URL and any exported
     * variables), and refuses anything but a local *_test database.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $connection = $app['db']->connection();
        $database = (string) $connection->getConfig('database');
        $host = (string) $connection->getConfig('host');

        if (! str_ends_with($database, '_test') || ! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException("Refusing to run tests on [{$host}/{$database}]: tests only run on a local *_test database.");
        }

        return $app;
    }
}
