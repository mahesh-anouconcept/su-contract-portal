<?php

use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\StubOrderLines;

/*
 * Two checkouts for the last unit of a tracked size, with committed data and real connections (the
 * pattern of AllowanceRaceTest): a throwaway database, and each stock take run by the real
 * OrderStock service in its own PHP process while this test holds the variant's row lock.
 */

beforeEach(function () {
    $base = config('database.connections.pgsql');
    $this->raceDatabase = 'su_portal_race_'.Str::lower(Str::random(8));
    config([
        'database.connections.race_admin' => $base,
        'database.connections.race' => [...$base, 'database' => $this->raceDatabase],
    ]);
    DB::connection('race_admin')->statement('create database '.$this->raceDatabase);
    expect(Artisan::call('migrate', ['--database' => 'race', '--force' => true]))->toBe(0);

    $db = $this->race = DB::connection('race');
    $now = ['created_at' => now(), 'updated_at' => now()];
    $this->contract = $db->table('contracts')->insertGetId(['name' => 'Race', 'slug' => 'race', 'status' => 'live', ...$now]);
    $account = $db->table('accounts')->insertGetId(['contract_id' => $this->contract, 'name' => 'Head office', ...$now]);
    $user = $db->table('users')->insertGetId(['name' => 'Racer', 'email' => 'racer@race.test', 'password' => 'x', 'activated_at' => now(), ...$now]);
    $this->person = $db->table('contract_user')->insertGetId(['contract_id' => $this->contract, 'user_id' => $user, 'account_id' => $account, 'is_main_admin' => true, ...$now]);
    $type = $db->table('lunar_product_types')->insertGetId(['name' => 'Uniform', ...$now]);
    $product = $db->table('lunar_products')->insertGetId(['product_type_id' => $type, 'status' => 'published', ...$now]);
    $db->table('contract_products')->insert(['contract_id' => $this->contract, 'product_id' => $product, ...$now]);
    $taxClass = $db->table('lunar_tax_classes')->insertGetId(['name' => 'GST', 'default' => true, ...$now]);
    $this->variant = $db->table('lunar_product_variants')->insertGetId(['product_id' => $product, 'tax_class_id' => $taxClass, 'sku' => 'RACE-1', 'stock' => 1, 'purchasable' => 'in_stock', ...$now]);
    $this->product = $product;
});

afterEach(function () {
    DB::connection('race')->disconnect();
    DB::purge('race');
    DB::connection('race_admin')->statement('drop database if exists '.$this->raceDatabase.' with (force)');
    DB::connection('race_admin')->disconnect();
});

/** A new order with one line for one unit of the tracked size. */
function stockRaceOrder(): int
{
    $t = test();
    $order = StubOrderLines::order($t->contract, $t->race);
    $line = StubOrderLines::line($t->contract, $t->person, $t->product, 1, [], $order, $t->race);
    $t->race->table('lunar_order_lines')->where('id', $line)->update(['purchasable_type' => 'product_variant', 'purchasable_id' => $t->variant]);

    return $order;
}

function startStockTake(int $order): InvokedProcess
{
    $t = test();
    $connection = config('database.connections.pgsql');

    return Process::env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $connection['host'], 'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $t->raceDatabase, 'DB_USERNAME' => (string) $connection['username'], 'DB_PASSWORD' => (string) $connection['password'],
        'DB_APP_ROLE' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        'RACE_CONTRACT' => (string) $t->contract, 'RACE_ORDER' => (string) $order,
    ])->timeout(60)->start([PHP_BINARY, __DIR__.'/fixtures/stock-writer.php']);
}

function waitForBlockedStockTakes(string $database, int $count): void
{
    $deadline = microtime(true) + 20;

    while (microtime(true) < $deadline) {
        $blocked = DB::connection('race_admin')->scalar(
            "select count(*) from pg_stat_activity where datname = ? and application_name = 'stock-race' and wait_event_type = 'Lock'",
            [$database],
        );

        if ((int) $blocked >= $count) {
            return;
        }

        usleep(50_000);
    }

    throw new RuntimeException("Expected {$count} blocked stock takes.");
}

it('lets exactly one of two checkouts racing for the last unit succeed, and stock is never negative', function () {
    [$one, $two] = [stockRaceOrder(), stockRaceOrder()];
    $this->race->beginTransaction();
    $this->race->table('lunar_product_variants')->where('id', $this->variant)->lockForUpdate()->first();

    $first = startStockTake($one);
    $second = startStockTake($two);
    waitForBlockedStockTakes($this->raceDatabase, 2);
    $this->race->commit();

    $outputs = collect([$first->wait()->output(), $second->wait()->output()])->sort()->values();

    expect($outputs[0])->toBe('ok')
        ->and($outputs[1])->toContain('is out of stock')
        ->and((int) $this->race->table('lunar_product_variants')->where('id', $this->variant)->value('stock'))->toBe(0)
        ->and($this->race->table('stock_movements')->where('product_variant_id', $this->variant)->count())->toBe(1)
        ->and((int) $this->race->table('lunar_order_lines')->where('purchasable_id', $this->variant)->sum('stock_held'))->toBe(1);
});
