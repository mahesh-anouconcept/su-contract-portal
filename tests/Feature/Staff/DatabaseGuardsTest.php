<?php

use App\Auth\RestoreGrants;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Auth\SuperAdminFloor;
use App\Lunar\LunarPanelServiceProvider;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffRestoreGrant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lunar\Admin\Models\Staff;

/*
 * The database refuses writes that get around the staff role rules, whichever code path makes them
 * (migration 2026_12_09_165253). Each case below skips the app's own checks on purpose.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    $this->superAdminRole = Role::query()->where('name', Role::SUPER_ADMIN)->sole();
});

it('refuses query-builder writes that take one of the last two super admins out of the count', function (Closure $write) {
    [, $b] = [superAdmin(), superAdmin()];

    expect(fn () => DB::transaction(fn () => $write($b, $this->superAdminRole)))->toThrow(QueryException::class, 'At least two active super admins');

    expect(SuperAdminFloor::activeCount())->toBe(2)
        ->and(rolesOf($b))->toBe([Role::SUPER_ADMIN]);
})->with([
    'soft delete' => [fn (Staff $b) => Staff::query()->whereKey($b->id)->update(['deleted_at' => now()])],
    'hard delete' => [fn (Staff $b) => DB::table('lunar_staff')->where('id', $b->id)->delete()],
    'deactivate' => [fn (Staff $b) => DB::table('lunar_staff')->where('id', $b->id)->update(['deactivated_at' => now()])],
    'remove app MFA' => [fn (Staff $b) => DB::table('lunar_staff')->where('id', $b->id)->update(['app_authentication_secret' => null])],
    'un-activate' => [fn (Staff $b) => DB::table('lunar_staff')->where('id', $b->id)->update(['activated_at' => null])],
    'remove the role, past the app flag' => [function (Staff $b, Role $role) {
        DB::select("select set_config('app.staff_roles_write', 'on', true)");
        DB::table('model_has_roles')->where('model_id', $b->id)->where('role_id', $role->id)->delete();
    }],
]);

it('lets the same writes through while a third super admin remains', function () {
    [, , $c] = [superAdmin(), superAdmin(), superAdmin()];

    Staff::query()->whereKey($c->id)->update(['deleted_at' => now()]);

    expect(SuperAdminFloor::activeCount())->toBe(2);
});

it('refuses an MFA removal saved from a partly loaded model, with the readable message', function () {
    [, $b] = [superAdmin(), superAdmin()];
    $partial = Staff::query()->select(['id', 'email'])->findOrFail($b->id);

    expect(fn () => $partial->forceFill(['app_authentication_secret' => null])->save())->toThrow(StaffRoleRefused::class, 'At least two active super admins')
        ->and(Staff::query()->findOrFail($b->id)->getAppAuthenticationSecret())->not->toBeNull();
});

it('re-counts under the lock: once this transaction has demoted one, the database refuses the next, even past the app', function () {
    [$a, $b, $c] = [superAdmin(), superAdmin(), superAdmin()];
    signedIn($a);
    stepUp($a, StaffRoles::STEP_UP_SUPER_ADMIN, $c->id);
    app(StaffRoles::class)->setRoles($c, [], $a);

    DB::select("select set_config('app.staff_roles_write', 'on', true)");
    expect(fn () => DB::transaction(fn () => DB::table('model_has_roles')->where('model_id', $b->id)->delete()))
        ->toThrow(QueryException::class, 'At least two active super admins');
});

it('refuses renaming or deleting super_admin, or renaming another role to it, through the query builder', function () {
    $other = Role::query()->where('name', 'Order desk')->sole();

    expect(fn () => DB::transaction(fn () => Role::query()->whereKey($this->superAdminRole->id)->update(['name' => 'boss'])))->toThrow(QueryException::class, "can't be renamed")
        ->and(fn () => DB::transaction(fn () => Role::query()->whereKey($this->superAdminRole->id)->update(['guard_name' => 'web'])))->toThrow(QueryException::class, "can't be renamed")
        ->and(fn () => DB::transaction(fn () => DB::table('roles')->where('id', $this->superAdminRole->id)->delete()))->toThrow(QueryException::class, "can't be renamed or deleted")
        ->and(fn () => DB::transaction(fn () => DB::table('roles')->where('id', $other->id)->update(['name' => Role::SUPER_ADMIN])))->toThrow(QueryException::class);

    expect($this->superAdminRole->fresh()->name)->toBe(Role::SUPER_ADMIN);
});

it('refuses storing or renaming a permission under a reserved ability name, through the query builder', function (string $reserved) {
    $assigned = Permission::query()->where('name', 'ViewAny:Staff')->sole();

    expect(fn () => DB::transaction(fn () => Permission::query()->whereKey($assigned->id)->update(['name' => $reserved])))->toThrow(QueryException::class, 'reserved')
        ->and(fn () => DB::transaction(fn () => DB::table('permissions')->insert(['name' => $reserved, 'guard_name' => 'staff', 'created_at' => now(), 'updated_at' => now()])))->toThrow(QueryException::class, 'reserved');

    expect(Permission::query()->where('name', $reserved)->exists())->toBeFalse();
})->with(LunarPanelServiceProvider::RESERVED_ABILITIES);

it('refuses restore grants written anywhere but RestoreGrants, so restore.any stays closed', function () {
    $admin = superAdmin();
    $target = staffMember();

    expect(fn () => DB::transaction(fn () => StaffRestoreGrant::query()->create(['staff_id' => $target->id, 'granted_by' => $admin->id])))->toThrow(QueryException::class, 'Restore grants change only through')
        ->and(fn () => DB::transaction(fn () => DB::table('staff_restore_grants')->insert(['staff_id' => $target->id, 'granted_by' => $admin->id])))->toThrow(QueryException::class, 'Restore grants change only through');

    expect(RestoreGrants::holds($target))->toBeFalse()
        ->and(Gate::forUser($target)->allows('restore.any'))->toBeFalse();

    // A real grant can't be revoked or removed around the service either.
    signedIn($admin);
    stepUp($admin, RestoreGrants::STEP_UP_GRANT, $target->id);
    app(RestoreGrants::class)->grant($target, $admin);
    expect(fn () => DB::transaction(fn () => DB::table('staff_restore_grants')->where('staff_id', $target->id)->delete()))->toThrow(QueryException::class, 'Restore grants change only through')
        ->and(RestoreGrants::holds($target))->toBeTrue();
});

it('locks every role involved in an assignment, in id order, before reading their permissions', function () {
    $by = signedIn(staffWith(['Update:Staff', 'ViewAny:Staff']));
    $role = roleWith(['ViewAny:Staff'], 'Viewer');
    $target = staffMember(roles: []);

    DB::enableQueryLog();
    app(StaffRoles::class)->setRoles($target, [$role->id], $by);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    // Rows locked by an open transaction are invisible to a second test connection (they are not
    // committed), so the lock is checked on the statement itself: the roles are locked FOR UPDATE,
    // in id order, before the permissions of the requested roles are read.
    $lock = $queries->search(fn (string $sql): bool => str_contains($sql, 'from "roles"') && str_contains($sql, 'order by "id" asc for update'));
    $readAfterLock = $queries->slice((int) $lock + 1)->contains(fn (string $sql): bool => str_contains($sql, 'from "permissions"') && str_contains($sql, '"role_has_permissions"."role_id" in'));

    expect($lock)->not->toBeFalse()->and($readAfterLock)->toBeTrue();
});
