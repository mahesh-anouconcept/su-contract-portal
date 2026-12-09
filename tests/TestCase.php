<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before any trait setup, including RefreshDatabase wiping the database.
     * Refuse anything but a *_test database, so a stray environment variable can never wipe real data.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $database = (string) $app['config']->get('database.connections.'.$app['config']->get('database.default').'.database');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to run tests on database [{$database}]: tests only run on a *_test database.");
        }

        return $app;
    }
}
