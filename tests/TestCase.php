<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before any trait setup, including RefreshDatabase wiping the database.
     * Asks the live database server which database and address it really is, so no setting
     * (DB_URL, connect_via_*, exported variables) can redirect the wipe. Local *_test only.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $connection = $app['db']->connection();
        $live = $connection->selectOne('select current_database() as db, host(inet_server_addr()) as addr');
        $database = (string) $live->db;
        $host = (string) ($live->addr ?? 'local socket');

        if (! str_ends_with($database, '_test') || ! in_array($host, ['127.0.0.1', '::1', 'local socket'], true)) {
            throw new RuntimeException("Refusing to run tests on [{$host}/{$database}]: tests only run on a local *_test database.");
        }

        return $app;
    }
}
