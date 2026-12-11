<?php

use App\Auth\RestoreGrants;
use App\Auth\StaffAccounts;
use App\Auth\StaffPermissions;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Lunar\LunarPanelServiceProvider;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffRestoreGrant;
use App\Models\User;
use App\Policies\RolePolicy;
use App\Policies\StaffPolicy;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Lunar\Admin\Filament\Resources\StaffResource;
use Lunar\Models\ProductOption;

beforeEach(fn () => app(StaffRoles::class)->seedRoles());

afterEach(fn () => LunarPanelServiceProvider::prohibitShieldCommands(runningTests: true, production: false));

it('lets the restore gate pass only active super admins and staff with an active restore grant', function () {
    $admin = superAdmin();
    $granted = staffMember();
    $this->actingAs($admin, 'staff');
    stepUp($admin, RestoreGrants::STEP_UP_GRANT, $granted->id);
    app(RestoreGrants::class)->grant($granted, $admin);

    expect(Gate::forUser($admin)->allows('restore.any'))->toBeTrue()
        ->and(Gate::forUser($granted)->allows('restore.any'))->toBeTrue()
        ->and(Gate::forUser(staffMember())->allows('restore.any'))->toBeFalse()
        ->and(Gate::forUser(staffWith(StaffPermissions::names()))->allows('restore.any'))->toBeFalse()
        ->and(Gate::forUser(staffMember(mfa: false, roles: ['super_admin']))->allows('restore.any'))->toBeFalse()
        ->and(Gate::forUser(superAdmin(['deactivated_at' => now()]))->allows('restore.any'))->toBeFalse()
        ->and(Gate::forUser(User::factory()->create())->allows('restore.any'))->toBeFalse();

    $granted->forceFill(['deactivated_at' => now()])->save();
    expect(Gate::forUser($granted->fresh())->allows('restore.any'))->toBeFalse();
});

it('creates and revokes restore grants only by a super admin with a fresh code, audited', function () {
    $admin = superAdmin();
    $target = staffMember();
    $this->actingAs($admin, 'staff');
    $grants = app(RestoreGrants::class);

    expect(fn () => $grants->grant($target, $admin))->toThrow(StaffRoleRefused::class, 'fresh code')
        ->and(fn () => $grants->grant($target, staffWith(StaffPermissions::names())))->toThrow(StaffRoleRefused::class, 'Only a super admin')
        ->and(fn () => $grants->grant($admin, $admin))->toThrow(StaffRoleRefused::class, 'already restore')
        ->and(StaffRestoreGrant::query()->count())->toBe(0);

    stepUp($admin, RestoreGrants::STEP_UP_GRANT, $target->id);
    $grants->grant($target, $admin);
    expect(RestoreGrants::holds($target))->toBeTrue();

    expect(fn () => $grants->revoke($target, $admin))->toThrow(StaffRoleRefused::class, 'fresh code');
    stepUp($admin, RestoreGrants::STEP_UP_REVOKE, $target->id, steps: 1);
    $grants->revoke($target, $admin);

    $grant = StaffRestoreGrant::query()->sole();
    $audits = DB::table('audits')->where('auditable_type', $grant->getMorphClass())->where('auditable_id', $grant->id)->orderBy('id')->get();
    expect(RestoreGrants::holds($target))->toBeFalse()
        ->and($grant->revoked_by)->toBe($admin->id)
        ->and($audits->pluck('event')->all())->toBe(['created', 'updated'])
        ->and($audits->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->all())->toBe([$admin->id]);
});

it('can never store restore.any or a Lunar permission name, so no role or person can hold one', function (string $name) {
    expect(fn () => Permission::query()->create(['name' => $name, 'guard_name' => 'staff']))->toThrow(LogicException::class, 'reserved');
    expect(Permission::query()->where('name', $name)->exists())->toBeFalse();
})->with(LunarPanelServiceProvider::RESERVED_ABILITIES);

it('stores only registry permissions on the staff guard', function (string $name, string $guard) {
    expect(fn () => Permission::query()->create(['name' => $name, 'guard_name' => $guard]))->toThrow(LogicException::class, 'registry');
})->with([
    'restore permission' => ['Restore:Staff', 'staff'],
    'force delete permission' => ['ForceDelete:Role', 'staff'],
    'unknown' => ['Anything', 'staff'],
    'client guard' => ['ViewAny:Staff', 'web'],
]);

it('has no Restore or ForceDelete permission anywhere, and no restore or force-delete policy methods', function () {
    $names = [...StaffPermissions::names(), ...FilamentShield::getEntitiesPermissions(), ...Permission::query()->pluck('name')->all()];

    expect(array_filter($names, fn (string $name) => preg_match('/^(Restore|ForceDelete)/i', $name) === 1))->toBe([]);

    foreach ([StaffPolicy::class, RolePolicy::class] as $policy) {
        expect(array_filter(get_class_methods($policy), fn (string $method) => preg_match('/restore|forceDelete/i', $method) === 1))->toBe([]);
    }
});

it('keeps the permission registry equal to the permissions Shield generates, so none lacks a plain label', function () {
    expect(array_values(array_diff(StaffPermissions::names(), StaffPermissions::actionOnly())))->toEqualCanonicalizing(FilamentShield::getEntitiesPermissions());
});

it('grants nothing through Gate::before or Gate::after that a stored permission does not name', function () {
    $admin = superAdmin();

    foreach (['anything-at-all', 'Restore:Staff', 'ForceDelete:Role', 'catalog:manage-products', 'ViewAny:Order'] as $ability) {
        expect(Gate::forUser($admin)->allows($ability))->toBeFalse();
    }

    // Spatie's check of stored permissions is the only before-callback; there are no after-callbacks.
    $gate = Gate::getFacadeRoot();
    $before = (fn () => $this->beforeCallbacks)->call($gate);
    $after = (fn () => $this->afterCallbacks)->call($gate);
    expect($after)->toBe([])->and($before)->toHaveCount(1)
        ->and((new ReflectionFunction($before[0]))->getFileName())->toContain('spatie/laravel-permission')
        ->and(config('filament-shield.super_admin.define_via_gate'))->toBeFalse()
        ->and(config('filament-shield.panel_user.enabled'))->toBeFalse();
});

it('allows write-lunar-catalogue only to active staff with MFA who hold the option values permission', function () {
    $option = new ProductOption;
    $holder = staffWith(['Manage:ProductOptionValues']);

    expect(Gate::forUser(superAdmin())->allows('write-lunar-catalogue', $option))->toBeTrue()
        ->and(Gate::forUser($holder)->allows('write-lunar-catalogue', $option))->toBeTrue()
        ->and(Gate::forUser($holder)->allows('write-lunar-catalogue'))->toBeTrue()
        ->and(Gate::forUser(staffWith(['ViewAny:Product', 'Create:ProductOption']))->allows('write-lunar-catalogue', $option))->toBeFalse()
        ->and(Gate::forUser(staffMember())->allows('write-lunar-catalogue', $option))->toBeFalse()
        ->and(Gate::forUser(staffWith(['Manage:ProductOptionValues'], ['app_authentication_secret' => null]))->allows('write-lunar-catalogue', $option))->toBeFalse()
        ->and(Gate::forUser(staffWith(['Manage:ProductOptionValues'], ['deactivated_at' => now()]))->allows('write-lunar-catalogue', $option))->toBeFalse()
        ->and(Gate::forUser(User::factory()->create())->allows('write-lunar-catalogue', $option))->toBeFalse();
});

it('keeps write-lunar-catalogue reserved: no stored permission may carry the name', function () {
    expect(LunarPanelServiceProvider::RESERVED_ABILITIES)->toContain('write-lunar-catalogue')
        ->and(Permission::query()->where('name', 'write-lunar-catalogue')->exists())->toBeFalse();
});

it('has a policy for every resource model on the staff panel, and strict authorization on', function () {
    $panel = Filament::getPanel('lunar');

    expect($panel->isAuthorizationStrict())->toBeTrue();

    foreach ($panel->getResources() as $resource) {
        expect(Gate::getPolicyFor($resource::getModel()))->not->toBeNull("{$resource} has no policy");
    }
});

it('refuses Shield\'s super-admin, setup and seeder commands outside tests, and its generators in production', function () {
    LunarPanelServiceProvider::prohibitShieldCommands(runningTests: false, production: false);

    foreach (['shield:super-admin', 'shield:setup', 'shield:seeder'] as $command) {
        expect(Artisan::call($command, ['--no-interaction' => true]))->toBe(1);
    }
    expect(file_exists(database_path('seeders/ShieldSeeder.php')))->toBeFalse();

    LunarPanelServiceProvider::prohibitShieldCommands(runningTests: false, production: true);

    foreach (['shield:generate', 'shield:install', 'shield:publish'] as $command) {
        expect(Artisan::call($command, ['--no-interaction' => true]))->toBe(1);
    }

    expect(DB::table('model_has_roles')->count())->toBe(0);
});

it('retires Lunar\'s own staff screens: their routes no longer exist', function () {
    $this->actingAs(superAdmin(), 'staff');

    expect(Route::has('filament.lunar.resources.staff.acl'))->toBeFalse()
        ->and(Route::has('filament.lunar.resources.staff.create'))->toBeFalse()
        ->and(Route::has('filament.lunar.resources.staff.edit'))->toBeFalse()
        ->and(Filament::getPanel('lunar')->getResources())->not->toContain(StaffResource::class);

    $this->get('/admin/staff/access-control')->assertNotFound();
    $this->get('/admin/staff/create')->assertNotFound();
    $this->get('/admin/staff/1/edit')->assertNotFound();
});

/** A staff member holding an active restore grant, plus a non-super admin with every permission. */
function grantHolder(): array
{
    $admin = superAdmin();
    $holder = staffMember();
    test()->actingAs($admin, 'staff');
    stepUp($admin, RestoreGrants::STEP_UP_GRANT, $holder->id);
    app(RestoreGrants::class)->grant($holder, $admin);

    return [$admin, $holder, staffWith(StaffPermissions::names())];
}

it('refuses every change to a restore grant holder by anyone but an active super admin', function () {
    [$admin, $holder, $manager] = grantHolder();
    $roles = app(StaffRoles::class);
    $accounts = app(StaffAccounts::class);
    $this->actingAs($manager, 'staff');
    $role = Role::query()->where('name', 'Order desk')->firstOrFail();
    $other = Role::query()->where('name', '!=', 'Order desk')->where('name', '!=', 'super_admin')->firstOrFail();

    expect(fn () => $roles->setRoles($holder, [], $manager))->toThrow(StaffRoleRefused::class, 'allowed to restore')
        ->and(fn () => $roles->setRoles($holder, [$role->id, $other->id], $manager))->toThrow(StaffRoleRefused::class, 'allowed to restore')
        ->and(fn () => $accounts->deactivate($holder, $manager))->toThrow(StaffRoleRefused::class, 'allowed to restore');

    expect(rolesOf($holder))->toBe(['Order desk'])
        ->and($holder->fresh()->deactivated_at)->toBeNull()
        ->and(RestoreGrants::holds($holder))->toBeTrue();

    $holder->forceFill(['deactivated_at' => now()])->save();
    expect(fn () => $accounts->reactivate($holder->fresh(), $manager))->toThrow(StaffRoleRefused::class, 'allowed to restore');
});

it('lets a super admin change a grant holder, and revokes the grant, audited, when they are deactivated', function () {
    [$admin, $holder, $manager] = grantHolder();
    $this->actingAs($admin, 'staff');
    $other = Role::query()->where('name', '!=', 'Order desk')->where('name', '!=', 'super_admin')->firstOrFail();
    $roles = app(StaffRoles::class);

    $roles->setRoles($holder, [$other->id], $admin);
    expect(rolesOf($holder))->toBe([$other->name])->and(RestoreGrants::holds($holder))->toBeTrue();

    app(StaffAccounts::class)->deactivate($holder, $admin);

    $grant = StaffRestoreGrant::query()->where('staff_id', $holder->id)->firstOrFail();
    expect(RestoreGrants::holds($holder))->toBeFalse()
        ->and($grant->revoked_by)->toBe($admin->id)
        ->and(DB::table('audits')->where('auditable_type', $grant->getMorphClass())->where('auditable_id', $grant->id)->where('event', 'updated')->count())->toBeGreaterThan(0);

    app(StaffAccounts::class)->reactivate($holder->fresh(), $admin);
    expect(Gate::forUser($holder->fresh())->allows('restore.any'))->toBeFalse();
});

it('still lets a non super admin change and deactivate staff who hold no grant', function () {
    $manager = staffWith(StaffPermissions::names());
    $plain = staffMember();
    $this->actingAs($manager, 'staff');

    app(StaffAccounts::class)->deactivate($plain, $manager);

    expect($plain->fresh()->deactivated_at)->not->toBeNull();
});
