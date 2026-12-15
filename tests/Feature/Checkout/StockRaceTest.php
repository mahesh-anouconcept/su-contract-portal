<?php

use App\Orders\OrderRefused;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * Two real checkouts for the last unit of a tracked size, with committed data and real connections (the
 * pattern of AllowanceRaceTest): a throwaway database holds a whole shop (built here with the test
 * helpers, committed), and each buyer's Checkout::place runs in its own PHP process while this test holds
 * the variant's row lock. Both queue behind each other on the audit head and the variant; one wins, one is
 * refused, nothing deadlocks. That OrderStock takes its own batch lock on the variants before writing stock is
 * proved by the checkout test in CheckoutLockOrderTest. The order is employer-paid, so Stripe is never called.
 */

beforeEach(function () {
    $base = config('database.connections.pgsql');
    $this->raceDatabase = 'su_portal_race_'.Str::lower(Str::random(8));
    config([
        'database.connections.race_admin' => $base,
        'database.connections.race' => [...$base, 'database' => $this->raceDatabase],
        'database.connections.race_lock' => [...$base, 'database' => $this->raceDatabase],
    ]);
    DB::connection('race_admin')->statement('create database '.$this->raceDatabase);
    expect(Artisan::call('migrate', ['--database' => 'race', '--force' => true]))->toBe(0);

    // From here to the end of the test every model and helper writes (and commits) in the race database.
    DB::setDefaultConnection('race');
    $this->w = shopWorld();
    // One unit of a size inside both buyers' allowance: employer-paid, so no card payment (and no Stripe) is involved.
    DB::table('lunar_product_variants')->where('id', $this->w['tops']->id)->update(['stock' => 1]);
    $this->buyers = [$this->w['eastUser'], $this->w['eastAdmin']];

    foreach ($this->buyers as $buyer) {
        stockCart($buyer, $this->w['tops'], 1);
    }
    $this->logBefore = is_file(storage_path('logs/laravel.log')) ? filesize(storage_path('logs/laravel.log')) : 0;
});

afterEach(function () {
    DB::setDefaultConnection('pgsql');
    DB::connection('race')->disconnect();
    DB::connection('race_lock')->disconnect();
    DB::purge('race');
    DB::purge('race_lock');
    DB::connection('race_admin')->statement('drop database if exists '.$this->raceDatabase.' with (force)');
    DB::connection('race_admin')->disconnect();
});

function startRaceCheckout($buyer): InvokedProcess
{
    $t = test();
    $connection = config('database.connections.pgsql');

    return Process::env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $connection['host'], 'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $t->raceDatabase, 'DB_USERNAME' => (string) $connection['username'], 'DB_PASSWORD' => (string) $connection['password'],
        'DB_APP_ROLE' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'STRIPE_KEY' => '', 'STRIPE_SECRET' => '',
        'RACE_CONTRACT' => (string) $t->w['contract']->id, 'RACE_USER' => (string) $buyer->user_id, 'RACE_MEMBER' => (string) $buyer->id, 'RACE_DELIVERY' => 'branch:'.$t->w['east']->id,
    ])->timeout(90)->start([PHP_BINARY, __DIR__.'/fixtures/checkout-writer.php']);
}

/** @param  list<InvokedProcess>  $processes */
function waitForBlockedRaceCheckouts(string $database, int $count, array $processes): void
{
    $deadline = microtime(true) + 40;

    while (microtime(true) < $deadline) {
        $blocked = DB::connection('race_admin')->scalar(
            "select count(*) from pg_stat_activity where datname = ? and application_name = 'checkout-race' and wait_event_type = 'Lock'",
            [$database],
        );

        if ((int) $blocked >= $count) {
            return;
        }

        foreach ($processes as $process) {
            if (! $process->running()) {
                throw new RuntimeException('A checkout ended before it reached the lock: '.$process->wait()->output().$process->wait()->errorOutput());
            }
        }

        usleep(100_000);
    }

    throw new RuntimeException("Expected {$count} blocked checkouts.");
}

it('lets exactly one of two real checkouts for the last unit succeed, refuses the other, and never deadlocks', function () {
    $lock = DB::connection('race_lock');
    $lock->beginTransaction();
    $lock->table('lunar_product_variants')->where('id', $this->w['tops']->id)->lockForUpdate()->first();

    $first = startRaceCheckout($this->buyers[0]);
    $second = startRaceCheckout($this->buyers[1]);
    waitForBlockedRaceCheckouts($this->raceDatabase, 2, [$first, $second]);
    $lock->commit();

    $outputs = collect([$first->wait()->output(), $second->wait()->output()])->sort()->values();

    expect($outputs[0])->toBe('ok')
        ->and($outputs[1])->toStartWith('refused: '.OrderRefused::class.': ')->toContain('out of stock')
        ->and($outputs->implode(' '))->not->toContain('eadlock')
        ->and((int) DB::table('lunar_product_variants')->where('id', $this->w['tops']->id)->value('stock'))->toBe(0)
        ->and(DB::table('stock_movements')->where('product_variant_id', $this->w['tops']->id)->count())->toBe(1)
        ->and(DB::table('order_details')->count())->toBe(1)
        ->and(DB::table('order_details')->value('state'))->not->toBe('awaiting_payment')
        ->and(file_exists(storage_path('logs/laravel.log')) ? file_get_contents(storage_path('logs/laravel.log'), false, null, $this->logBefore) : '')->not->toContain('Stripe');
});
