<?php

use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * The two-super-admin floor under real concurrency, with committed data. The per-test transaction
 * hides uncommitted rows from other connections, so this test builds its own throwaway database,
 * commits its fixtures there, and runs the competing writes from separate PHP processes while
 * this test holds the first transaction open. Only the database triggers decide. The database is
 * dropped afterwards, whatever happens.
 */

beforeEach(function () {
    $base = config('database.connections.pgsql');
    $this->raceDatabase = 'su_portal_race_'.Str::lower(Str::random(8));
    config([
        'database.connections.race_admin' => $base,
        'database.connections.race' => [...$base, 'database' => $this->raceDatabase],
    ]);
    DB::connection('race_admin')->statement('create database '.$this->raceDatabase);

    // Migrate the race database the way production is migrated (default connection switched only during the run).
    expect(Artisan::call('migrate', ['--database' => 'race', '--force' => true]))->toBe(0);

    $this->race = DB::connection('race');
    $this->race->statement("set app.staff_roles_write = 'on'");
    $superAdmin = $this->race->table('roles')->insertGetId(['name' => 'super_admin', 'guard_name' => 'staff', 'created_at' => now(), 'updated_at' => now()]);
    $this->staff = [];

    foreach (['a', 'b', 'c'] as $who) {
        $this->staff[$who] = $this->race->table('lunar_staff')->insertGetId([
            'first_name' => strtoupper($who), 'last_name' => 'Admin', 'email' => "{$who}@race.test", 'password' => 'x', 'admin' => false,
            'activated_at' => now(), 'app_authentication_secret' => 'secret',
        ]);
        $this->race->table('model_has_roles')->insert(['role_id' => $superAdmin, 'model_type' => 'staff', 'model_id' => $this->staff[$who]]);
    }

    $this->race->statement("set app.staff_roles_write = 'off'");
});

afterEach(function () {
    DB::connection('race')->disconnect();
    DB::purge('race');
    DB::connection('race_admin')->statement('drop database if exists '.$this->raceDatabase.' with (force)');
    DB::connection('race_admin')->disconnect();
});

/** Starts a writer process running $sql against the race database. */
function startRaceWriter(string $database, string $sql): InvokedProcess
{
    $connection = config('database.connections.pgsql');

    return Process::env([
        'RACE_DSN' => "pgsql:host={$connection['host']};port={$connection['port']};dbname={$database}",
        'RACE_USER' => (string) $connection['username'],
        'RACE_PASSWORD' => (string) $connection['password'],
        'RACE_SQL' => $sql,
    ])->start([PHP_BINARY, __DIR__.'/fixtures/race-writer.php']);
}

/** Waits until $count writer processes are blocked on a lock in the race database. */
function waitForBlockedWriters(string $database, int $count): void
{
    $deadline = microtime(true) + 10;

    while (microtime(true) < $deadline) {
        $blocked = DB::connection('race_admin')->scalar(
            "select count(*) from pg_stat_activity where datname = ? and application_name = 'floor-race-writer' and wait_event_type = 'Lock'",
            [$database],
        );

        if ((int) $blocked >= $count) {
            return;
        }

        usleep(50_000);
    }

    throw new RuntimeException("Expected {$count} blocked writers.");
}

/** Active super admins in the race database, as the triggers count them. */
function raceActiveSuperAdmins(): int
{
    return (int) DB::connection('race')->scalar('select count(*) from lunar_staff s where staff_is_active(s) and staff_holds_super_admin(s.id)');
}

it('makes a concurrent deactivation wait for a committed demotion, then refuses it', function () {
    $first = DB::connection('race');
    $first->beginTransaction();
    $first->statement("set local app.staff_roles_write = 'on'");
    $first->table('model_has_roles')->where('model_id', $this->staff['c'])->delete(); // three to two: allowed, lock held

    $writer = startRaceWriter($this->raceDatabase, "update lunar_staff set deactivated_at = now() where id = {$this->staff['b']}");
    waitForBlockedWriters($this->raceDatabase, 1);
    $first->commit();

    expect($writer->wait()->output())->toStartWith('refused:')->toContain('At least two active super admins')
        ->and(raceActiveSuperAdmins())->toBe(2);
});

it('serialises MFA enrolment with a role removal, so the overlap Codex found cannot leave one super admin', function () {
    // a and b are active; c holds the role but has not enrolled MFA yet.
    $this->race->table('lunar_staff')->where('id', $this->staff['c'])->update(['app_authentication_secret' => null]);

    $first = DB::connection('race');
    $first->beginTransaction();
    $first->statement("set local app.staff_roles_write = 'on'");
    $first->table('model_has_roles')->where('model_id', $this->staff['c'])->delete(); // c is inactive, but the lock is taken

    $enrol = startRaceWriter($this->raceDatabase, "update lunar_staff set app_authentication_secret = 'secret' where id = {$this->staff['c']}");
    $deactivate = startRaceWriter($this->raceDatabase, "update lunar_staff set deactivated_at = now() where id = {$this->staff['a']}");
    waitForBlockedWriters($this->raceDatabase, 2);
    $first->commit();

    expect($enrol->wait()->output())->toBe('ok')
        ->and($deactivate->wait()->output())->toStartWith('refused:')->toContain('At least two active super admins')
        ->and(raceActiveSuperAdmins())->toBe(2);
});
