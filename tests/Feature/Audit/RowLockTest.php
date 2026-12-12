<?php

use App\Models\Contract;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Decision 7 (B4a): every write lock is FOR NO KEY UPDATE, through one helper. A parent row locked
 * this way does not block the foreign key check of a child insert, which is what let an audited
 * write deadlock against the audit chain head.
 */

it('locks with FOR NO KEY UPDATE on PostgreSQL, for query builder and Eloquent alike', function () {
    expect(DB::table('contracts')->lockForWrite()->toSql())->toEndWith('for no key update')
        ->and(Contract::query()->lockForWrite()->toSql())->toEndWith('for no key update');
});

it('keeps lockForUpdate out of application code, so no call site bypasses the helper', function () {
    $offenders = [];
    foreach (projectPhpFiles(['app']) as $path => $code) {
        if (str_contains($code, 'lockForUpdate(')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('lets a child insert through a parent row locked for write, where FOR UPDATE would block it', function () {
    $base = config('database.connections.pgsql');
    $database = 'su_portal_race_'.Str::lower(Str::random(8));
    config([
        'database.connections.rl_admin' => $base,
        'database.connections.rl_a' => [...$base, 'database' => $database],
        'database.connections.rl_b' => [...$base, 'database' => $database],
    ]);
    $admin = DB::connection('rl_admin');
    $admin->statement('create database '.$database);

    try {
        expect(Artisan::call('migrate', ['--database' => 'rl_a', '--force' => true]))->toBe(0);
        $a = DB::connection('rl_a');
        $b = DB::connection('rl_b');
        $now = ['created_at' => now(), 'updated_at' => now()];
        $contract = $a->table('contracts')->insertGetId(['name' => 'Lock', 'slug' => 'lock', 'status' => 'live', ...$now]);
        $b->statement("set lock_timeout = '300ms'");

        $a->beginTransaction();
        $a->table('contracts')->where('id', $contract)->lockForWrite()->first();
        $b->table('allowance_groups')->insert(['contract_id' => $contract, 'name' => 'Child under NO KEY UPDATE', ...$now]);
        $a->rollBack();

        $a->beginTransaction();
        $a->table('contracts')->where('id', $contract)->lock(true)->first();
        expect(fn () => $b->table('allowance_groups')->insert(['contract_id' => $contract, 'name' => 'Child under FOR UPDATE', ...$now]))
            ->toThrow(QueryException::class, 'lock timeout');
        $a->rollBack();

        expect($b->table('allowance_groups')->where('contract_id', $contract)->count())->toBe(1);
    } finally {
        foreach (['rl_a', 'rl_b'] as $name) {
            DB::connection($name)->disconnect();
            DB::purge($name);
        }
        $admin->statement('drop database if exists '.$database.' with (force)');
        $admin->disconnect();
    }
});
