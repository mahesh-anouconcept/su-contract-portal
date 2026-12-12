<?php

use App\Auth\RestoreGrants;
use App\Auth\StaffAccounts;
use App\Auth\StaffPermissions;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Models\Audit;
use App\Models\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

beforeEach(function () {
    $this->roles = app(StaffRoles::class);
    $this->roles->seedRoles();
});

/** The role assignment audit rows for one staff member. */
function roleAudits(Staff $staff): array
{
    return DB::table('audits')->where('auditable_type', 'staff')->where('auditable_id', $staff->id)
        ->where('event', 'roles_changed')->orderBy('id')->get()
        ->map(fn (object $row): array => [json_decode($row->old_values, true), json_decode($row->new_values, true), $row->user_id === null ? null : (int) $row->user_id])
        ->all();
}

it('seeds the permissions, super_admin with all of them and the templates once, audited, and reruns without changes', function () {
    expect(Artisan::call('staff:seed-roles'))->toBe(0);
    $audits = DB::table('audits')->count();

    expect(Role::query()->where('name', Role::SUPER_ADMIN)->sole()->permissions()->pluck('name')->all())->toEqualCanonicalizing(StaffPermissions::names())
        ->and(Role::query()->whereIn('name', array_keys(StaffRoles::TEMPLATES))->count())->toBe(2)
        ->and(DB::table('audits')->where('event', 'permissions_changed')->count())->toBe(1)
        ->and(DB::table('audits')->where('event', 'created')->where('auditable_type', (new Role)->getMorphClass())->count())->toBe(3);

    expect(Artisan::call('staff:seed-roles'))->toBe(0)
        ->and(DB::table('audits')->count())->toBe($audits);
});

it('does not recreate a deleted template when the roles are seeded again', function () {
    $admin = signedIn(superAdmin());
    $template = Role::query()->where('name', 'Order desk')->sole();
    stepUp($admin, StaffRoles::STEP_UP_DELETE_ROLE, $template->id);
    $this->roles->deleteRole($template, $admin);

    expect(Artisan::call('staff:seed-roles'))->toBe(0)
        ->and(Role::query()->where('name', 'Order desk')->exists())->toBeFalse();
});

it('upgrades Task 3 admins (pending and activated) to super_admin, audited, while nobody holds it', function () {
    // A Task 3 database: admins had Lunar's admin flag and no role, and Lunar's old roles existed.
    // (beforeEach seeded the roles, but nobody holds super_admin yet.)
    $activated = staffMember(['admin' => true], roles: []);
    $pending = staffMember(['admin' => true, 'activated_at' => null], mfa: false, roles: []);
    $plain = staffMember(['admin' => false], roles: []);
    $legacy = Role::query()->create(['name' => 'admin', 'guard_name' => 'staff']);

    expect(Artisan::call('staff:seed-roles'))->toBe(0);

    expect(rolesOf($activated))->toBe([Role::SUPER_ADMIN])
        ->and(rolesOf($pending))->toBe([Role::SUPER_ADMIN])
        ->and(rolesOf($plain))->toBe([])
        ->and(roleAudits($activated))->toBe([[['roles' => []], ['roles' => [Role::SUPER_ADMIN]], null]])
        ->and(Role::query()->whereKey($legacy->id)->exists())->toBeFalse()
        ->and(DB::table('audits')->where('event', 'role_deleted')->where('auditable_id', $legacy->id)->count())->toBe(1);

    // The activated admin can open the panel again.
    usePanel('lunar');
    signedIn(Staff::query()->findOrFail($activated->id));
    $this->get('/admin/dashboard')->assertOk();

    // Once someone holds super_admin, the flag gives nothing: a later flagged record stays without a role.
    $later = staffMember(['admin' => true], roles: []);
    expect(Artisan::call('staff:seed-roles'))->toBe(0)
        ->and(rolesOf($later))->toBe([]);
});

it('lets staff with the permission give a role whose permissions they hold, with one audit row naming them', function () {
    $by = signedIn(staffWith(['Update:Staff', 'ViewAny:Staff']));
    $target = staffMember(roles: []);
    $role = roleWith(['ViewAny:Staff'], 'Viewer');

    $this->roles->setRoles($target, [$role->id], $by);

    expect(rolesOf($target))->toBe(['Viewer'])
        ->and(roleAudits($target))->toBe([[['roles' => []], ['roles' => ['Viewer']], $by->id]])
        ->and(Staff::query()->findOrFail($target->id)->can('ViewAny:Staff'))->toBeTrue();
});

it('refuses giving or removing a role with a permission the actor lacks, and changes nothing', function () {
    $by = signedIn(staffWith(['Update:Staff']));
    $strong = roleWith(['Update:Staff', 'Delete:Role'], 'Strong');
    $target = staffMember(roles: []);

    expect(fn () => $this->roles->setRoles($target, [$strong->id], $by))
        ->toThrow(StaffRoleRefused::class, 'permissions you have yourself');

    $holder = staffMember(roles: ['Strong']);
    expect(fn () => $this->roles->setRoles($holder, [], $by))
        ->toThrow(StaffRoleRefused::class, 'permissions you have yourself');

    expect(rolesOf($target))->toBe([])->and(rolesOf($holder))->toBe(['Strong'])
        ->and(roleAudits($target))->toBe([]);
});

it('refuses anyone changing their own roles, even a super admin', function () {
    $by = signedIn(superAdmin());

    expect(fn () => $this->roles->setRoles($by, [], $by))->toThrow(StaffRoleRefused::class, 'your own roles')
        ->and(rolesOf($by))->toBe([Role::SUPER_ADMIN]);
});

it('refuses role changes by staff without the permission, without MFA, or not active', function (Closure $makeBy) {
    $target = staffMember(roles: []);
    $role = Role::query()->where('name', 'Order desk')->sole();

    expect(fn () => $this->roles->setRoles($target, [$role->id], signedIn($makeBy())))->toThrow(AuthorizationException::class)
        ->and(rolesOf($target))->toBe([]);
})->with([
    'no Update:Staff' => [fn () => staffWith(['ViewAny:Staff'])],
    'super admin without MFA' => [fn () => staffMember(mfa: false, roles: ['super_admin'])],
    'deactivated super admin' => [fn () => superAdmin(['deactivated_at' => now()])],
]);

it('acts only as the signed-in person: another person passed as the actor is refused, and their code can\'t be used', function () {
    $admin = superAdmin();
    $signedIn = signedIn(staffWith(['Update:Staff', 'ViewAny:Staff']));
    $target = staffMember();
    $orderDesk = Role::query()->where('name', 'Order desk')->sole();

    expect(fn () => $this->roles->setRoles($target, [$orderDesk->id, Role::query()->where('name', Role::SUPER_ADMIN)->value('id')], $admin))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RestoreGrants::class)->grant($target, $admin))->toThrow(StaffRoleRefused::class, 'Only a super admin')
        ->and(fn () => app(StaffAccounts::class)->deactivate($target, $admin))->toThrow(AuthorizationException::class);

    expect(rolesOf($target))->toBe(['Order desk'])
        ->and(RestoreGrants::holds($target))->toBeFalse()
        ->and($signedIn->is(Auth::guard('staff')->user()))->toBeTrue();
});

it('gives roles on invitation only with Create:Staff', function () {
    $by = signedIn(staffWith(['Update:Staff', 'ViewAny:Staff']));
    $target = staffMember(roles: []);
    $role = roleWith(['ViewAny:Staff']);

    expect(fn () => DB::transaction(fn () => $this->roles->createWithRoles(fn (): Staff => $target, [$role->id], $by)))->toThrow(AuthorizationException::class)
        ->and(rolesOf($target))->toBe([]);
});

it('gives super_admin only by a super admin with a fresh code for that person', function () {
    $by = signedIn(superAdmin());
    $target = staffMember();
    $super = Role::query()->where('name', Role::SUPER_ADMIN)->sole();
    $orderDesk = Role::query()->where('name', 'Order desk')->sole();
    $this->actingAs($by, 'staff');

    // No code.
    expect(fn () => $this->roles->setRoles($target, [$super->id, $orderDesk->id], $by))->toThrow(StaffRoleRefused::class, 'fresh code');

    // A code confirmed for someone else.
    stepUp($by, StaffRoles::STEP_UP_SUPER_ADMIN, $by->id);
    expect(fn () => $this->roles->setRoles($target, [$super->id, $orderDesk->id], $by))->toThrow(StaffRoleRefused::class, 'fresh code');
    expect(rolesOf($target))->toBe(['Order desk']);

    // A code for this person works once.
    stepUp($by, StaffRoles::STEP_UP_SUPER_ADMIN, $target->id, steps: 1);
    $this->roles->setRoles($target, [$super->id, $orderDesk->id], $by);
    expect(rolesOf($target))->toBe(['Order desk', Role::SUPER_ADMIN]);
});

it('refuses super_admin from someone who holds every permission but is not a super admin', function () {
    $by = signedIn(staffWith(StaffPermissions::names()));
    $target = staffMember();
    $this->actingAs($by, 'staff');
    stepUp($by, StaffRoles::STEP_UP_SUPER_ADMIN, $target->id);

    expect(fn () => $this->roles->setRoles($target, [Role::query()->where('name', Role::SUPER_ADMIN)->value('id')], $by))
        ->toThrow(StaffRoleRefused::class, 'Only a super admin');
});

it('creates and edits roles only within the actor\'s own permissions, audited with before and after sets', function () {
    $by = signedIn(staffWith(['ViewAny:Role', 'Create:Role', 'Update:Role', 'ViewAny:Staff']));

    $role = $this->roles->saveRole(null, 'Viewer', 'Sees staff', ['ViewAny:Staff'], $by);
    $this->roles->saveRole($role, 'Viewer', 'Sees staff and roles', ['ViewAny:Staff', 'ViewAny:Role'], $by);

    $rows = DB::table('audits')->where('auditable_type', $role->getMorphClass())->where('auditable_id', $role->id)
        ->where('event', 'permissions_changed')->orderBy('id')->get();
    expect($rows->map(fn (object $row) => [json_decode($row->old_values, true), json_decode($row->new_values, true), (int) $row->user_id])->all())->toBe([
        [['permissions' => []], ['permissions' => ['ViewAny:Staff']], $by->id],
        [['permissions' => ['ViewAny:Staff']], ['permissions' => ['ViewAny:Role', 'ViewAny:Staff']], $by->id],
    ])->and($role->fresh()->description)->toBe('Sees staff and roles');

    expect(fn () => $this->roles->saveRole(null, 'Grabber', null, ['Update:Staff'], $by))
        ->toThrow(StaffRoleRefused::class, 'You can only give permissions you have yourself.')
        ->and(Role::query()->where('name', 'Grabber')->exists())->toBeFalse();
});

it('refuses editing or deleting super_admin, a role the actor holds, or a role with permissions they lack', function () {
    $by = signedIn(staffWith(['ViewAny:Role', 'Update:Role', 'Delete:Role']));
    $held = $by->roles()->sole();
    $stronger = roleWith(['Update:Staff']);
    $super = Role::query()->where('name', Role::SUPER_ADMIN)->sole();

    foreach ([[$super, 'can’t be changed'], [$held, 'a role you hold'], [$stronger, 'permissions you have yourself']] as [$role, $message]) {
        expect(fn () => $this->roles->saveRole($role, 'Renamed', null, [], $by))->toThrow(StaffRoleRefused::class, $message)
            ->and(fn () => $this->roles->deleteRole($role, $by))->toThrow(StaffRoleRefused::class, 'permanent');
    }

    // A super admin passes the restore gate, and still can't delete super_admin, even with a code.
    $admin = signedIn(superAdmin());
    stepUp($admin, StaffRoles::STEP_UP_DELETE_ROLE, $super->id);
    expect(fn () => $this->roles->deleteRole($super, $admin))->toThrow(StaffRoleRefused::class, 'can’t be changed');

    expect(Role::query()->where('name', 'Renamed')->exists())->toBeFalse()
        ->and($super->fresh()->permissions()->count())->toBe(count(StaffPermissions::names()));
});

it('refuses even a super admin editing super_admin, naming a role super_admin, or an unknown or reserved permission', function () {
    $by = signedIn(superAdmin());
    $super = Role::query()->where('name', Role::SUPER_ADMIN)->sole();

    expect(fn () => $this->roles->saveRole($super, Role::SUPER_ADMIN, null, [], $by))->toThrow(StaffRoleRefused::class, 'can’t be changed')
        ->and(fn () => $this->roles->saveRole(null, Role::SUPER_ADMIN, null, [], $by))->toThrow(StaffRoleRefused::class, 'reserved')
        ->and(fn () => $this->roles->saveRole(null, 'admin', null, [], $by))->toThrow(StaffRoleRefused::class, 'reserved')
        ->and(fn () => $this->roles->saveRole(Role::query()->where('name', 'Order desk')->sole(), 'staff', null, [], $by))->toThrow(StaffRoleRefused::class, 'reserved')
        ->and(fn () => $this->roles->saveRole(null, 'Restorers', null, ['restore.any'], $by))->toThrow(StaffRoleRefused::class, 'doesn’t exist')
        ->and(fn () => $this->roles->saveRole(null, 'Bypass', null, ['Restore:Staff'], $by))->toThrow(StaffRoleRefused::class, 'doesn’t exist');
});

it('deletes a role with one audit row holding its permissions and holders', function () {
    $by = signedIn(superAdmin());
    $role = roleWith(['ViewAny:Staff'], 'Temporary');
    $holder = staffMember(roles: ['Temporary']);

    // Permanent, so it needs a fresh code for this role.
    expect(fn () => $this->roles->deleteRole($role, $by))->toThrow(StaffRoleRefused::class, 'fresh code');
    stepUp($by, StaffRoles::STEP_UP_DELETE_ROLE, $role->id + 1);
    expect(fn () => $this->roles->deleteRole($role, $by))->toThrow(StaffRoleRefused::class, 'fresh code')
        ->and(Role::query()->whereKey($role->id)->exists())->toBeTrue();

    stepUp($by, StaffRoles::STEP_UP_DELETE_ROLE, $role->id, steps: 1);
    $this->roles->deleteRole($role, $by);

    $row = DB::table('audits')->where('event', 'role_deleted')->sole();
    expect(json_decode($row->old_values, true))->toBe(['name' => 'Temporary', 'permissions' => ['ViewAny:Staff'], 'holders' => [$holder->id]])
        ->and(Role::query()->whereKey($role->id)->exists())->toBeFalse()
        ->and(rolesOf($holder))->toBe([]);
});

it('refuses role and permission pivot writes outside the action, at the database and in the app', function () {
    $staff = staffMember(roles: []);
    $role = Role::query()->where('name', 'Order desk')->sole();
    $refusal = function (Closure $write): string {
        try {
            DB::transaction($write);
        } catch (QueryException|LogicException $refused) {
            return $refused->getMessage();
        }

        return 'not refused';
    };

    expect($refusal(fn () => $staff->assignRole($role)))->toContain('only through App\Auth\StaffRoles')
        ->and($refusal(fn () => $role->givePermissionTo('ViewAny:Staff')))->toContain('only through App\Auth\StaffRoles')
        ->and($refusal(fn () => $staff->givePermissionTo('ViewAny:Staff')))->toContain('only through App\Auth\StaffRoles')
        ->and($refusal(fn () => DB::table('model_has_roles')->insert(['role_id' => $role->id, 'model_type' => 'staff', 'model_id' => $staff->id])))->toContain('only through App\Auth\StaffRoles')
        ->and($refusal(fn () => DB::table('role_has_permissions')->delete()))->toContain('only through App\Auth\StaffRoles');

    // With the database flag forced on, the app's listener still refuses a write outside the action.
    expect($refusal(function () use ($staff, $role) {
        DB::select("select set_config('app.staff_roles_write', 'on', true)");
        $staff->assignRole($role);
    }))->toContain('only through App\Auth\StaffRoles');

    expect(rolesOf($staff))->toBe([])->and($role->permissions()->count())->toBe(0);
});

it('rolls a role change back when its audit row cannot be written', function () {
    $by = signedIn(superAdmin());
    $target = staffMember();
    $viewer = roleWith(['ViewAny:Staff']);
    Audit::creating(fn () => throw new RuntimeException('audit unavailable'));

    expect(fn () => $this->roles->setRoles($target, [$viewer->id], $by))->toThrow(RuntimeException::class, 'audit unavailable')
        ->and(rolesOf($target))->toBe(['Order desk']);
});
