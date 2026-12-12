<?php

use App\Audit\AuditChain;
use App\Audit\AuditRow;
use App\ContractEngine\AccountLock;
use App\Models\Account;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * B4b: the lock decision of B4a (FOR NO KEY UPDATE for a contract or account) proved with two real
 * PostgreSQL sessions at the same time. The test runs the app's own code (AccountLock, AuditRow,
 * AuditChain) on one session. A second session in its own process (tests/Support/lock_race_worker.php)
 * does what another request does. Each test makes a database of its own with a random name, outside
 * RefreshDatabase's transaction (which would hide the other session's rows), so parallel runs
 * never share one.
 */

pest()->group('two-connections');

/** @return array{0: string, 1: int, 2: int} the database name, the contract id and the account id */
function raceDatabase(?string &$database = null): array
{
    $base = config('database.connections.pgsql');
    $database = 'su_portal_race_'.Str::lower(Str::random(8)); // set by reference, so a failed setup is still dropped
    config([
        'database.connections.race_admin' => $base,
        'database.connections.race_a' => [...$base, 'database' => $database],
    ]);
    DB::connection('race_admin')->statement('create database '.$database);
    expect(Artisan::call('migrate', ['--database' => 'race_a', '--force' => true]))->toBe(0);

    $a = DB::connection('race_a');
    $now = ['created_at' => now(), 'updated_at' => now()];
    $contract = $a->table('contracts')->insertGetId(['name' => 'Race', 'slug' => 'race', 'status' => 'live', ...$now]);
    $account = $a->table('accounts')->insertGetId(['contract_id' => $contract, 'name' => 'Head office', ...$now]);

    // The app's code under test now works on the race database. RefreshDatabase's transaction stays on the test database.
    DB::setDefaultConnection('race_a');
    app(ContractContext::class)->set(Contract::query()->findOrFail($contract));

    return [$database, $contract, $account];
}

function raceCleanup(?string $database, string $testConnection): void
{
    DB::setDefaultConnection($testConnection);
    app(ContractContext::class)->clear();

    foreach (['race_a', 'race_admin'] as $name) {
        DB::connection($name)->disconnect();
    }

    if ($database !== null) {
        DB::connection('race_admin')->statement('drop database if exists '.$database.' with (force)');
    }

    DB::connection('race_admin')->disconnect();
    DB::purge('race_a');
    DB::purge('race_admin');
}

/**
 * Starts the other session. Returns once it holds its first lock (it printed READY).
 *
 * @return array{process: resource, pipe: resource}
 */
function startRaceWorker(string $mode, string $database, int $contract, int $account): array
{
    $c = config('database.connections.pgsql');
    $process = proc_open(
        [PHP_BINARY, base_path('tests/Support/lock_race_worker.php'), $mode, (string) $contract, (string) $account],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['RACE_HOST' => $c['host'], 'RACE_PORT' => (string) $c['port'], 'RACE_DATABASE' => $database, 'RACE_USER' => $c['username'], 'RACE_PASSWORD' => (string) $c['password'], 'PATH' => getenv('PATH') ?: ''],
    );
    expect($process)->not->toBeFalse();
    stream_set_timeout($pipes[1], 30);
    $first = trim((string) fgets($pipes[1]));

    if ($first !== 'READY') { // read stderr only on failure: it would block until the other session ends
        throw new RuntimeException('The second session did not get its first lock: '.stream_get_contents($pipes[2]));
    }

    return ['process' => $process, 'pipe' => $pipes[1]];
}

/** Waits for the other session to end. Returns what it printed after READY, and its exit code. */
function finishRaceWorker(array $worker): array
{
    $output = stream_get_contents($worker['pipe']);
    $code = proc_close($worker['process']);
    $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $output))));

    return ['lines' => $lines, 'exit' => $code, 'waited' => in_array('WAITED', $lines, true), 'commit' => collect($lines)->first(fn (string $l): bool => str_starts_with($l, 'COMMIT ')), 'error' => collect($lines)->first(fn (string $l): bool => str_starts_with($l, 'ERROR '))];
}

function commitTimeOf(?string $line): float
{
    return (float) Str::after((string) $line, 'COMMIT ');
}

it('does not deadlock an audited write against a contract held for write, and waits its turn on the audit chain', function () {
    $testConnection = DB::getDefaultConnection();
    $database = null;

    try {
        [$database, $contract, $account] = raceDatabase($database);
        $race = DB::connection('race_a');
        $race->statement("set lock_timeout = '20s'");

        // This session is a request holding the contract and account (AccountLock), about to write an audited row.
        $race->beginTransaction();
        expect(AccountLock::lock([$account]))->toBe([$account]);

        // The other session holds the audit chain head and inserts an audited child row of the same contract: the order that deadlocked under FOR UPDATE.
        $worker = startRaceWorker('audited-write', $database, $contract, $account);
        AuditRow::write(Account::query()->findOrFail($account), 'updated', null, ['name' => 'Head office'], ['name' => 'Head office'], $contract);
        $returned = microtime(true);
        $race->commit();
        $other = finishRaceWorker($worker);

        // No deadlock on either side, and this write came after the other session's commit: it waited for the head, it did not skip the queue.
        expect($other['error'])->toBeNull()->and($other['exit'])->toBe(0)->and($other['waited'])->toBeTrue()->and($other['commit'])->not->toBeNull()
            ->and($returned)->toBeGreaterThanOrEqual(commitTimeOf($other['commit']))
            ->and($race->table('allowance_groups')->where('contract_id', $contract)->count())->toBe(1)
            ->and(app(AuditChain::class)->problem())->toBeNull();
    } finally {
        raceCleanup($database, $testConnection);
    }
});

it('control: the same race does deadlock when the contract is held with FOR UPDATE, so the test can fail', function () {
    $testConnection = DB::getDefaultConnection();
    $database = null;

    try {
        [$database, $contract, $account] = raceDatabase($database);
        $race = DB::connection('race_a');
        $race->statement("set lock_timeout = '20s'");
        $race->beginTransaction();
        Contract::query()->whereKey($contract)->lockForDelete()->firstOrFail(); // FOR UPDATE: what B4a replaced for in-place writes

        $worker = startRaceWorker('audited-write', $database, $contract, $account);
        $here = null;

        try {
            AuditRow::write(Account::query()->findOrFail($account), 'updated', null, [], [], $contract);
        } catch (QueryException $deadlock) {
            $here = $deadlock->getCode();
        }

        $race->rollBack();
        $other = finishRaceWorker($worker);

        // PostgreSQL ends one of the two sessions with SQLSTATE 40P01 (deadlock detected).
        expect(array_filter([$here, $other['error'] === null ? null : substr($other['error'], 6)]))->toContain('40P01');
    } finally {
        raceCleanup($database, $testConnection);
    }
});

it('serialises two writers of one contract: an account closed in flight is gone when the waiting writer gets the lock', function () {
    $testConnection = DB::getDefaultConnection();
    $database = null;

    try {
        [$database, $contract, $account] = raceDatabase($database);
        $race = DB::connection('race_a');
        $race->statement("set lock_timeout = '20s'");

        // The other session holds the contract for write and closes the account (a soft delete), as a deactivation does.
        $worker = startRaceWorker('contract-write', $database, $contract, $account);
        $race->beginTransaction();
        $attached = AccountLock::lock([$account]); // waits for the other session's commit
        $returned = microtime(true);
        $race->commit();
        $other = finishRaceWorker($worker);

        expect($other['error'])->toBeNull()->and($other['exit'])->toBe(0)->and($other['waited'])->toBeTrue()
            ->and($returned)->toBeGreaterThanOrEqual(commitTimeOf($other['commit']))
            ->and($attached)->toBe([]); // the attach sees the account gone, instead of landing on it
    } finally {
        raceCleanup($database, $testConnection);
    }
});
