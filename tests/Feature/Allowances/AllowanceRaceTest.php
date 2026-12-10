<?php

use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\StubOrderLines;

/*
 * Two checkouts at once, with committed data and real connections (the same pattern as 4A's
 * FloorRaceTest): a throwaway database, fixtures committed there, and each checkout run by the
 * real Allowances service in its own PHP process while this test holds an account row lock.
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
    StubOrderLines::createTables('race');
    $now = ['created_at' => now(), 'updated_at' => now()];
    $this->contract = $db->table('contracts')->insertGetId(['name' => 'Race', 'status' => 'live', ...$now]);
    $account = $db->table('accounts')->insertGetId(['contract_id' => $this->contract, 'name' => 'Head office', ...$now]);
    $user = $db->table('users')->insertGetId(['name' => 'Racer', 'email' => 'racer@race.test', 'password' => 'x', 'activated_at' => now(), ...$now]);
    $this->person = $db->table('contract_user')->insertGetId(['contract_id' => $this->contract, 'user_id' => $user, 'account_id' => $account, 'is_main_admin' => true, ...$now]);
    $type = $db->table('lunar_product_types')->insertGetId(['name' => 'Uniform', ...$now]);
    $this->groups = [];
    $this->products = [];
    $this->accounts = [];

    foreach (['Tops', 'Pants'] as $name) {
        $product = $db->table('lunar_products')->insertGetId(['product_type_id' => $type, 'status' => 'published', ...$now]);
        $db->table('contract_products')->insert(['contract_id' => $this->contract, 'product_id' => $product, ...$now]);
        $group = $db->table('allowance_groups')->insertGetId(['contract_id' => $this->contract, 'name' => $name, ...$now]);
        $db->table('allowance_group_products')->insert(['contract_id' => $this->contract, 'allowance_group_id' => $group, 'product_id' => $product, ...$now]);
        $this->accounts[$name] = $db->table('allowance_accounts')->insertGetId(['contract_id' => $this->contract, 'membership_id' => $this->person, 'allowance_group_id' => $group, 'period_start' => '2026-03-01', 'period_end' => '2027-03-01', ...$now]);
        $this->groups[$name] = $group;
        $this->products[$name] = $product;
    }
});

afterEach(function () {
    DB::connection('race')->disconnect();
    DB::purge('race');
    DB::connection('race_admin')->statement('drop database if exists '.$this->raceDatabase.' with (force)');
    DB::connection('race_admin')->disconnect();
});

/** Gives the racer $quantity units of a group. */
function raceGrant(int $account, int $quantity): void
{
    $t = test();
    $t->race->table('allowance_entries')->insert(['contract_id' => $t->contract, 'allowance_account_id' => $account, 'type' => 'grant', 'quantity' => $quantity,
        'source' => 'start', 'period_start' => '2026-03-01', 'effective_on' => '2026-03-01', 'created_at' => now()]);
}

/**
 * A new order with one line per group, in the given order. Returns its reserve requests.
 *
 * @param  list<string>  $groups
 */
function raceOrder(array $groups): array
{
    $t = test();
    $order = $t->race->table('stub_orders')->insertGetId(['contract_id' => $t->contract]);

    return array_map(fn (string $group) => [
        'line' => $t->race->table('stub_order_lines')->insertGetId(['contract_id' => $t->contract, 'order_id' => $order, 'membership_id' => $t->person, 'product_id' => $t->products[$group], 'quantity' => 1]),
        'group' => $t->groups[$group],
        'quantity' => 1,
    ], $groups);
}

/** Starts a checkout process that reserves $requests against the race database. */
function startCheckout(array $requests): InvokedProcess
{
    $t = test();
    $connection = config('database.connections.pgsql');

    return Process::env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => (string) $connection['host'], 'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $t->raceDatabase, 'DB_USERNAME' => (string) $connection['username'], 'DB_PASSWORD' => (string) $connection['password'],
        'DB_APP_ROLE' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        'RACE_CONTRACT' => (string) $t->contract, 'RACE_REQUESTS' => json_encode($requests),
    ])->timeout(30)->start([PHP_BINARY, __DIR__.'/fixtures/reserve-writer.php']);
}

/** Waits until $count checkout processes are blocked on a lock. */
function waitForBlockedCheckouts(string $database, int $count): void
{
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        $blocked = DB::connection('race_admin')->scalar(
            "select count(*) from pg_stat_activity where datname = ? and application_name = 'allowance-race' and wait_event_type = 'Lock'",
            [$database],
        );

        if ((int) $blocked >= $count) {
            return;
        }

        usleep(50_000);
    }

    throw new RuntimeException("Expected {$count} blocked checkouts.");
}

it('lets exactly one of two checkouts racing for the last unit succeed', function () {
    raceGrant($this->accounts['Tops'], 1);
    [$one, $two] = [raceOrder(['Tops']), raceOrder(['Tops'])];
    $this->race->beginTransaction();
    $this->race->table('allowance_accounts')->where('id', $this->accounts['Tops'])->lockForUpdate()->first();

    $first = startCheckout($one);
    $second = startCheckout($two);
    waitForBlockedCheckouts($this->raceDatabase, 2);
    $this->race->commit();

    $outputs = collect([$first->wait()->output(), $second->wait()->output()])->sort()->values();

    expect($outputs[0])->toBe('ok')
        ->and($outputs[1])->toStartWith('refused: Not enough Tops allowance left: 0 available, 1 needed.')
        ->and((int) $this->race->table('allowance_entries')->where('allowance_account_id', $this->accounts['Tops'])->sum('quantity'))->toBe(0)
        ->and($this->race->table('allowance_entries')->where('type', 'reserve')->count())->toBe(1);
});

it('lets two orders touching the same groups in opposite order both finish, without a deadlock', function () {
    raceGrant($this->accounts['Tops'], 2);
    raceGrant($this->accounts['Pants'], 2);
    [$one, $two] = [raceOrder(['Tops', 'Pants']), raceOrder(['Pants', 'Tops'])];
    $this->race->beginTransaction();
    $this->race->table('allowance_accounts')->where('id', min($this->accounts))->lockForUpdate()->first();

    $first = startCheckout($one);
    $second = startCheckout($two);
    waitForBlockedCheckouts($this->raceDatabase, 2);
    $this->race->commit();

    expect($first->wait()->output())->toBe('ok')
        ->and($second->wait()->output())->toBe('ok')
        ->and($this->race->table('allowance_entries')->where('type', 'reserve')->count())->toBe(4);
});

