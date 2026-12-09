<?php

use App\Auth\StaffAccounts;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Auth\SuperAdminFloor;
use App\Models\Role;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    $this->superAdminRole = Role::query()->where('name', Role::SUPER_ADMIN)->sole();
});

/** $by removes super_admin from $target, with a fresh step-up code. */
function demote(Staff $target, Staff $by, int $steps = 0): void
{
    test()->actingAs($by, 'staff');
    stepUp($by, StaffRoles::STEP_UP_SUPER_ADMIN, $target->id, $steps);
    app(StaffRoles::class)->setRoles($target, [], $by);
}

it('demotes super admins one at a time down to two, then refuses', function () {
    [$a, $b, $c] = [superAdmin(), superAdmin(), superAdmin()];

    demote($c, $a);
    expect(SuperAdminFloor::activeCount())->toBe(2);

    expect(fn () => demote($b, $a, steps: 1))->toThrow(StaffRoleRefused::class, 'At least two active super admins')
        ->and(rolesOf($b))->toBe([Role::SUPER_ADMIN]);
});

it('counts only activated, active, not deleted super admins with MFA', function () {
    superAdmin();
    superAdmin();
    superAdmin(['activated_at' => null]);
    superAdmin(['deactivated_at' => now()]);
    staffMember(mfa: false, roles: ['super_admin']);
    tap(superAdmin())->delete();

    expect(SuperAdminFloor::activeCount())->toBe(2);
});

it('refuses soft-deleting, deactivating or removing the app MFA of one of the last two super admins', function () {
    [$a, $b] = [superAdmin(), superAdmin()];
    signedIn($a);

    expect(fn () => DB::transaction(fn () => $b->delete()))->toThrow(StaffRoleRefused::class, 'At least two active super admins');
    expect(fn () => app(StaffAccounts::class)->deactivate($b, $a))->toThrow(StaffRoleRefused::class, 'At least two active super admins');
    $provider = Filament::getPanel('lunar')->getMultiFactorAuthenticationProviders()['app'];
    expect(fn () => $provider->saveSecret($b, null))->toThrow(StaffRoleRefused::class, 'At least two active super admins');

    $fresh = Staff::query()->findOrFail($b->id);
    expect($fresh->trashed())->toBeFalse()
        ->and($fresh->getAttribute('deactivated_at'))->toBeNull()
        ->and($fresh->getAppAuthenticationSecret())->not->toBeNull()
        ->and(SuperAdminFloor::activeCount())->toBe(2);
});

it('allows those changes when a third super admin remains, and for staff who are not super admins', function () {
    [$a, $b, $c] = [superAdmin(), superAdmin(), superAdmin()];
    $other = staffMember();
    signedIn($a);

    app(StaffAccounts::class)->deactivate($c, $a);
    DB::transaction(fn () => $other->delete());

    expect(SuperAdminFloor::activeCount())->toBe(2)
        ->and(Staff::withTrashed()->findOrFail($other->id)->trashed())->toBeTrue();
});

it('never lets the only super admin go either', function () {
    $only = superAdmin();

    expect(fn () => DB::transaction(fn () => $only->delete()))->toThrow(StaffRoleRefused::class, 'At least two active super admins');
});

it('holds the floor lock until the transaction ends, so a concurrent demotion waits and then sees the new count', function () {
    [$a, $b, $c] = [superAdmin(), superAdmin(), superAdmin()];

    // This connection takes the lock (the test runs in an open transaction) and demotes one.
    demote($c, $a);

    // A second connection, like a second request, cannot take the lock until this transaction ends.
    config(['database.connections.second_admin' => config('database.connections.pgsql')]);
    $second = DB::connection('second_admin');
    expect($second->selectOne('select pg_try_advisory_xact_lock(?) as locked', [SuperAdminFloor::LOCK_KEY])->locked)->toBeFalse();
    $second->disconnect();

    // Once it gets the lock it re-counts, and this transaction's demotion leaves only two.
    expect(fn () => demote($b, $a, steps: 1))->toThrow(StaffRoleRefused::class, 'At least two active super admins');
});
