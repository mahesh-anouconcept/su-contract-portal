<?php

/*
 * Run by CachedBootLockTest in a separate PHP process. Boots the app from the cached config and
 * routes named by APP_CONFIG_CACHE and APP_ROUTES_CACHE, sends staff panel requests through the
 * HTTP kernel and prints the results as JSON. The staff record it needs is rolled back.
 */

use App\Auth\StaffRoles;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use PragmaRX\Google2FAQRCode\Google2FA;

require __DIR__.'/../../../../vendor/autoload.php';
$app = require __DIR__.'/../../../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);

$result = [];
$guest = $kernel->handle(Request::create('/admin/staff'));
$result['guest'] = [$guest->getStatusCode(), $guest->headers->get('Location')];
$result['configCached'] = $app->configurationIsCached();
$result['routesCached'] = $app->routesAreCached();

DB::beginTransaction();

try {
    $staff = new Staff;
    $staff->forceFill([
        'first_name' => 'No', 'last_name' => 'Role', 'email' => 'no-role@example.com', 'password' => 'unused password here',
        'activated_at' => now(), 'app_authentication_secret' => app(Google2FA::class)->generateSecretKey(16),
    ])->save();
    $app['auth']->guard('staff')->setUser($staff);

    $result['roleless'] = $kernel->handle(Request::create('/admin/dashboard'))->getStatusCode();
    $result['rolelessStaffScreen'] = $kernel->handle(Request::create('/admin/staff'))->getStatusCode();

    // The same person with a role is let in, so the refusals above are the lock, not a broken boot.
    app(StaffRoles::class)->seedRoles();
    app(StaffRoles::class)->assignFromConsole($staff, ['Order desk']);
    $result['withRole'] = $kernel->handle(Request::create('/admin/dashboard'))->getStatusCode();
} finally {
    DB::rollBack();
}

echo json_encode($result, JSON_THROW_ON_ERROR);
