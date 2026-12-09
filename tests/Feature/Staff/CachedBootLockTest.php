<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * Production runs from `config:cache` and `route:cache`. The panel lock must hold there too: the
 * deferral from task 6A. Caches are written to a temporary folder, never bootstrap/cache.
 */
it('keeps the staff panel closed to guests and to staff without a role when booted from cached config and routes', function () {
    $dir = sys_get_temp_dir().'/su-cached-boot-'.Str::random(12);
    File::ensureDirectoryExists($dir);
    $database = config('database.connections.pgsql');
    $env = [
        'APP_ENV' => 'testing',
        'APP_CONFIG_CACHE' => "{$dir}/config.php",
        'APP_ROUTES_CACHE' => "{$dir}/routes.php",
        'DB_CONNECTION' => 'pgsql',
        'DB_URL' => '',
        'DB_HOST' => $database['host'],
        'DB_PORT' => (string) $database['port'],
        'DB_DATABASE' => $database['database'],
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
    ];

    try {
        Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', 'config:cache'])->throw();
        Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', 'route:cache'])->throw();

        $probe = Process::path(base_path())->env($env)->run([PHP_BINARY, __DIR__.'/fixtures/cached-boot-probe.php'])->throw();
        $result = json_decode($probe->output(), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        File::deleteDirectory($dir);
    }

    expect($result['configCached'])->toBeTrue()
        ->and($result['routesCached'])->toBeTrue()
        ->and($result['guest'][0])->toBe(302)
        ->and($result['guest'][1])->toEndWith('/admin/login')
        ->and($result['roleless'])->toBe(403)
        ->and($result['rolelessStaffScreen'])->toBe(403)
        ->and($result['withRole'])->toBe(200)
        ->and(file_exists(base_path('bootstrap/cache/config.php')))->toBeFalse()
        ->and(file_exists(base_path('bootstrap/cache/routes-v7.php')))->toBeFalse();
});
