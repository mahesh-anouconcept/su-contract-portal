<?php

use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * The owner runs `db:seed --class=DemoSeeder` on a real database, where no transaction wraps the run. Feature tests
 * run inside RefreshDatabase's transaction, so they cannot see a write that needs its own transaction (AuditRow
 * refuses to write outside one). This file lives outside tests/Feature so it gets no RefreshDatabase: it starts with
 * DB::transactionLevel() at 0 and rebuilds the database (migrate:fresh, as RefreshDatabase does) before and after, so
 * other tests in the process see a clean one. Truncation cannot do this: the audit and allowance tables refuse it.
 */
uses(TestCase::class);

beforeEach(fn () => Artisan::call('migrate:fresh'));
afterEach(fn () => Artisan::call('migrate:fresh'));

it('seeds a real database outside any transaction, twice', function () {
    expect(DB::transactionLevel())->toBe(0);

    foreach ([1, 2] as $run) {
        expect(Artisan::call('db:seed', ['--class' => DemoSeeder::class]))->toBe(0, "run {$run} failed: ".Artisan::output())
            ->and(DB::transactionLevel())->toBe(0);
    }

    expect(DB::table('contracts')->count())->toBe(3)
        ->and(DB::table('order_details')->count())->toBeGreaterThan(10);
});
