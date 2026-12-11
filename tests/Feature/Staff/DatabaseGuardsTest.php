<?php

use App\Auth\Notifications\StaffInvited;
use App\Auth\RestoreGrants;
use App\Auth\StaffAccounts;
use App\Auth\StaffInvitations;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Auth\SuperAdminFloor;
use App\Lunar\LunarPanelServiceProvider;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffRestoreGrant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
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

it('takes the staff-access lock before reading the actor, roles or permissions, and before any audit row', function (Closure $change) {
    $by = signedIn(superAdmin());
    $role = roleWith(['ViewAny:Staff'], 'Viewer');
    $target = staffMember(roles: []);

    DB::enableQueryLog();
    $change($by, $role, $target);
    $queries = collect(DB::getQueryLog())->pluck('query')->values();
    DB::disableQueryLog();

    $lock = $queries->search(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock'));
    $firstRead = $queries->search(fn (string $sql): bool => preg_match('/from "(roles|permissions|model_has_roles|audits)"|into "audits"/', $sql) === 1);

    expect($lock)->not->toBeFalse()->and($lock)->toBeLessThan($firstRead);
})->with([
    'change roles' => [fn (Staff $by, Role $role, Staff $target) => app(StaffRoles::class)->setRoles($target, [$role->id], $by)],
    'save a role' => [fn (Staff $by, Role $role) => app(StaffRoles::class)->saveRole($role, 'Viewer 2', null, ['ViewAny:Staff'], $by)],
    'invite' => [fn (Staff $by, Role $role) => app(StaffInvitations::class)->inviteNew('new@example.test', 'New', 'Person', [$role->id], $by)],
    'deactivate' => [fn (Staff $by, Role $role, Staff $target) => app(StaffAccounts::class)->deactivate($target, $by)],
    'resend an invitation' => [fn (Staff $by, Role $role, Staff $target) => app(StaffInvitations::class)->invite(pendingInvitee(), $by)],
    'revoke an invitation' => [fn (Staff $by, Role $role, Staff $target) => app(StaffInvitations::class)->revoke(pendingInvitee(), $by)],
]);

/** A pending staff member with no role, to invite (the invitation email is faked). */
function pendingInvitee(): Staff
{
    Notification::fake();

    return staffMember(['activated_at' => null], mfa: false, roles: []);
}

it('takes the staff-access lock before locking the invitee when an invitation is accepted', function () {
    $by = signedIn(superAdmin());
    $invitee = staffMember(['activated_at' => null], mfa: false, roles: ['Order desk']);
    Notification::fake();
    app(StaffInvitations::class)->invite($invitee, $by);
    $token = null;
    Notification::assertSentTo($invitee, StaffInvited::class, function (StaffInvited $mail) use (&$token): bool {
        $token = Str::afterLast(parse_url($mail->url, PHP_URL_PATH), '/');

        return true;
    });
    Auth::guard('staff')->forgetUser();

    DB::enableQueryLog();
    expect(app(StaffInvitations::class)->accept((string) $token, 'a long and unusual passphrase 42'))->toBeTrue();
    $queries = collect(DB::getQueryLog())->pluck('query')->values();
    DB::disableQueryLog();

    $lock = $queries->search(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock'));
    $rowLock = $queries->search(fn (string $sql): bool => str_contains($sql, 'from "lunar_staff"') && preg_match('/for (no key )?update/', $sql) === 1);

    expect($lock)->not->toBeFalse()->and($rowLock)->not->toBeFalse()->and($lock)->toBeLessThan($rowLock);
});

it('re-reads the actor under the lock: a permission removed before the lock is granted is already gone', function () {
    $by = signedIn(staffWith(['Create:Role', 'ViewAny:Role']));
    $held = $by->roles()->sole();

    // Another admin removes Create:Role from the actor's role (committed before this action takes the lock).
    asStaff(superAdmin(), fn () => app(StaffRoles::class)->saveRole($held, $held->name, null, ['ViewAny:Role'], Auth::guard('staff')->user()));

    expect(fn () => app(StaffRoles::class)->saveRole(null, 'Empty', null, [], $by))->toThrow(AuthorizationException::class)
        ->and(Role::query()->where('name', 'Empty')->exists())->toBeFalse();
});

it('gives roles on invitation only to the person being invited, never to an existing record', function () {
    $by = signedIn(staffWith(['Create:Staff', 'ViewAny:Staff', 'ViewAny:Role']));
    $existing = staffMember(['activated_at' => null], mfa: false, roles: []);
    $role = roleWith(['ViewAny:Staff']);

    expect(fn () => DB::transaction(fn () => app(StaffRoles::class)->createWithRoles(fn (): Staff => Staff::query()->findOrFail($existing->id), [$role->id], $by)))
        ->toThrow(StaffRoleRefused::class, 'person being invited')
        ->and(rolesOf($existing))->toBe([]);
});
