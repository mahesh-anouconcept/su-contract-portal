<?php

namespace App\Auth;

use App\Audit\StaffAudit;
use App\ContractEngine\BlueprintEditing;
use App\Lunar\LunarPanelServiceProvider;
use App\Models\Permission;
use App\Models\Role;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Lunar\Admin\Models\Staff;
use Spatie\Permission\PermissionRegistrar;

/**
 * The only way staff roles and role permissions change. Every change:
 * - is made by the person signed in on the staff guard, who is the one authorised, the one whose
 *   one-time code is used and the one named in the audit row;
 * - follows the grant rules: you can only give (or take away) what you hold yourself, nobody
 *   changes their own roles or a role they hold, `super_admin` can't be edited, and only a super
 *   admin with a fresh one-time code (StepUp, action `grant-super-admin`) adds or removes it;
 * - permanently deleting a role needs the `restore.any` gate and a fresh code (`delete-role`);
 * - runs in one transaction with one audit row holding the before and after sets;
 * - is the only writer the pivot tables accept (a scoped flag here, a listener on Spatie's events,
 *   and database triggers refuse every other attach or detach);
 * - clears Spatie's permission cache after commit.
 */
final class StaffRoles
{
    public const GUARD = 'staff';

    public const STEP_UP_SUPER_ADMIN = 'grant-super-admin';

    public const STEP_UP_DELETE_ROLE = 'delete-role';

    /** Giving the permission to act on behalf of a client person: to a role (target: the role id, or NEW_ROLE) or to a staff member (target: the staff id). */
    public const STEP_UP_ACT_ON_BEHALF = 'grant-act-on-behalf';

    /** The step-up target for a role that does not exist yet. */
    public const NEW_ROLE = 'new-role';

    /** Lunar's own roles from before Task 4A. Removed by seedRoles(); nothing grants them any more. */
    public const LEGACY_LUNAR_ROLES = ['admin', 'staff'];

    /** Editable templates, seeded once. Their permissions grow as catalogue and order screens open. */
    public const TEMPLATES = [
        'Catalogue editor' => 'Looks after products, variants and images. Catalogue permissions are added as those screens open.',
        'Order desk' => 'Handles orders and customer questions. Order permissions are added as those screens open.',
    ];

    private static bool $writing = false;

    public function __construct(private readonly StepUp $stepUp) {}

    /** Is a role or permission write by this action in progress? (Asked by the pivot listener.) */
    public static function isWriting(): bool
    {
        return self::$writing;
    }

    /**
     * Sets a staff member's roles to exactly the given roles.
     *
     * @param  list<int>  $roleIds
     */
    public function setRoles(Staff $target, array $roleIds, Staff $by): void
    {
        DB::transaction(fn () => $this->applyRoles($target, $roleIds, $this->actor($by, 'Update:Staff'), false));
    }

    /**
     * Creates a new pending staff member (by calling $create here, inside the invitation's
     * transaction and under the staff-access lock) and gives them their first roles. There is no
     * way to pass an existing record: changing anyone else's roles needs Update:Staff.
     *
     * @param  Closure(): Staff  $create
     * @param  list<int>  $roleIds
     */
    public function createWithRoles(Closure $create, array $roleIds, Staff $by): Staff
    {
        $this->assertInTransaction();
        $by = $this->actor($by, 'Create:Staff');
        $target = $create();

        if (! $target->wasRecentlyCreated || $target->getAttribute('activated_at') !== null || $this->roleIdsOf($target) !== []) {
            throw new StaffRoleRefused('Roles can only be given here to the person being invited. Use “Change roles” for anyone else.');
        }

        $this->applyRoles($target, $roleIds, $by, true);

        return $target;
    }

    /**
     * The grant rules and the write, for an actor returned by actor() (the staff-access lock is
     * held, so every role and permission read here is current until this transaction ends).
     *
     * @param  list<int>  $roleIds
     */
    private function applyRoles(Staff $target, array $roleIds, Staff $by, bool $isNewPerson): void
    {
        $this->assertInTransaction();

        if ($target->is($by)) {
            throw new StaffRoleRefused('You can’t change your own roles. Ask another admin.');
        }

        $target = Staff::query()->whereKey($target->getKey())->lockForWrite()->firstOrFail();
        $before = $this->rolesOf($target);
        $requested = Role::query()->with('permissions')->where('guard_name', self::GUARD)->whereKey($roleIds)->get();

        if ($requested->count() !== count(array_unique($roleIds))) {
            throw new StaffRoleRefused('One of the chosen roles no longer exists. Reload the page and try again.');
        }

        $changed = $requested->diff($before)->merge($before->diff($requested));

        if ($changed->isEmpty()) {
            return;
        }

        if (RestoreGrants::holds($target) && ! PanelAccess::isActiveSuperAdmin($by)) {
            throw new StaffRoleRefused('Only a super admin can change someone who is allowed to restore.');
        }

        $held = $this->permissionsOf($by);

        $added = $requested->diff($before)->reject(fn (Role $role): bool => $role->isSuperAdmin());

        if ($added->contains(fn (Role $role): bool => $role->permissions->contains('name', BlueprintEditing::PERMISSION)) && ! PanelAccess::isActiveSuperAdmin($by)) {
            throw new StaffRoleRefused('Only a super admin can give the permission to edit a contract’s blueprint.');
        }

        if ($added->contains(fn (Role $role): bool => $role->permissions->contains('name', ActingOnBehalf::PERMISSION))) {
            if ($isNewPerson) {
                throw new StaffRoleRefused('A role that lets someone act on behalf of a client person can’t be given while inviting. Invite them first, then use “Change roles”.');
            }

            $this->assertActOnBehalfStepUp($target->getKey());
        }

        foreach ($changed as $role) {
            if ($role->isSuperAdmin()) {
                $this->assertSuperAdminStepUp($by, $target);
            } elseif ($role->permissions->pluck('name')->diff($held)->isNotEmpty()) {
                throw new StaffRoleRefused("You can only give or remove roles whose permissions you have yourself. “{$role->name}” has permissions you don’t.");
            }
        }

        if ($before->contains(fn (Role $role): bool => $role->isSuperAdmin()) && ! $requested->contains(fn (Role $role): bool => $role->isSuperAdmin())) {
            SuperAdminFloor::assertCanLose($target);
        }

        $this->write(fn () => $this->syncStaffRoles($target, $requested));

        StaffAudit::record($target, 'roles_changed', $by, ['roles' => $this->names($before)], ['roles' => $this->names($requested)]);
    }

    /**
     * Creates a role, or changes an existing role's name, description and permissions.
     *
     * @param  list<string>  $permissions
     */
    public function saveRole(?Role $role, string $name, ?string $description, array $permissions, Staff $by): Role
    {
        return DB::transaction(function () use ($role, $name, $description, $permissions, $by): Role {
            $by = $this->actor($by, $role === null ? 'Create:Role' : 'Update:Role');

            if ($role !== null) {
                $role = Role::query()->with('permissions')->whereKey($role->getKey())->firstOrFail();
                $this->assertMayChange($role, $by);
            }

            // Reserved: super_admin, and Lunar's old role names, which staff:seed-roles removes on every deploy.
            if (in_array($name, [Role::SUPER_ADMIN, ...self::LEGACY_LUNAR_ROLES], true)) {
                throw new StaffRoleRefused('That name is reserved. Choose another name.');
            }

            $permissions = array_values(array_unique($permissions));
            $unknown = array_diff($permissions, StaffPermissions::names());

            if ($unknown !== []) {
                throw new StaffRoleRefused('One of the chosen permissions doesn’t exist. Reload the page and try again.');
            }

            if (array_diff($permissions, $this->permissionsOf($by)->all()) !== []) {
                throw new StaffRoleRefused('You can only give permissions you have yourself.');
            }

            $before = $role?->permissions->pluck('name')->sort()->values()->all() ?? [];

            if (in_array(BlueprintEditing::PERMISSION, $permissions, true) && ! in_array(BlueprintEditing::PERMISSION, $before, true) && ! PanelAccess::isActiveSuperAdmin($by)) {
                throw new StaffRoleRefused('Only a super admin can give the permission to edit a contract’s blueprint.');
            }

            if (in_array(ActingOnBehalf::PERMISSION, $permissions, true) && ! in_array(ActingOnBehalf::PERMISSION, $before, true)) {
                $this->assertActOnBehalfStepUp($role?->getKey() ?? self::NEW_ROLE);
            }

            $role ??= new Role(['guard_name' => self::GUARD]);
            $role->fill(['name' => $name, 'description' => $description])->save();

            $this->syncPermissions($role, $before, $permissions, $by);

            return $role;
        });
    }

    /**
     * Deletes a role for good. Like every permanent delete, it needs the `restore.any` gate and a
     * fresh one-time code (action `delete-role`, bound to this role).
     */
    public function deleteRole(Role $role, Staff $by): void
    {
        DB::transaction(function () use ($role, $by): void {
            $by = $this->actor($by, 'Delete:Role');

            if (! Gate::forUser($by)->allows('restore.any')) {
                throw new StaffRoleRefused('Deleting a role is permanent, so only a super admin or someone allowed to restore can do it.');
            }

            $role = Role::query()->with('permissions')->whereKey($role->getKey())->firstOrFail();
            $this->assertMayChange($role, $by);

            if (! $this->stepUp->consume(self::GUARD, self::STEP_UP_DELETE_ROLE, $role->getKey())) {
                throw new StaffRoleRefused('Enter a fresh code from your authenticator app to delete this role.');
            }

            $holders = $role->users()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            StaffAudit::record($role, 'role_deleted', $by,
                ['name' => $role->name, 'permissions' => $role->permissions->pluck('name')->sort()->values()->all(), 'holders' => $holders],
                []);

            $this->write(fn () => $role->delete());
        });
    }

    /**
     * Console only (deploys, the first-admin command, tests). Idempotent:
     * - creates every registry permission and gives `super_admin` all of them;
     * - creates the templates the first time only, so a deleted template stays deleted;
     * - removes Lunar's old `admin` and `staff` roles and any permission stored under a reserved name;
     * - upgrade from Task 3: while nobody holds `super_admin`, every staff record with Lunar's old
     *   `admin` flag (pending or activated) is given it, audited, so the first admin keeps access.
     */
    public function seedRoles(): void
    {
        $this->assertConsole();

        DB::transaction(function (): void {
            SuperAdminFloor::lock();
            $this->removeLegacyRoles();

            foreach (StaffPermissions::names() as $name) {
                Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => self::GUARD]);
            }

            $firstSeed = ! Role::query()->where(['name' => Role::SUPER_ADMIN, 'guard_name' => self::GUARD])->exists();

            $superAdmin = Role::query()->with('permissions')->firstOrCreate(
                ['name' => Role::SUPER_ADMIN, 'guard_name' => self::GUARD],
                ['description' => 'Holds every permission. It can’t be edited, so someone can always manage the portal.'],
            );
            $before = $superAdmin->permissions->pluck('name')->sort()->values()->all();
            $this->syncPermissions($superAdmin, $before, StaffPermissions::names(), null);

            if ($firstSeed) {
                foreach (self::TEMPLATES as $name => $description) {
                    Role::query()->firstOrCreate(['name' => $name, 'guard_name' => self::GUARD], ['description' => $description]);
                }
            }

            $this->upgradeTask3Admins($superAdmin);
        });
    }

    /** Lunar's pre-4A roles and any permission under a reserved name go, with their assignments (audited). */
    private function removeLegacyRoles(): void
    {
        $roles = Role::query()->with('permissions')->where('guard_name', self::GUARD)->whereIn('name', self::LEGACY_LUNAR_ROLES)->get();

        foreach ($roles as $role) {
            $holders = $role->users()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            StaffAudit::record($role, 'role_deleted', null,
                ['name' => $role->name, 'permissions' => $role->permissions->pluck('name')->sort()->values()->all(), 'holders' => $holders],
                []);
            $this->write(fn () => $role->delete());
        }

        $reserved = Permission::query()->whereIn('name', LunarPanelServiceProvider::RESERVED_ABILITIES)->get();

        foreach ($reserved as $permission) {
            $this->write(fn () => $permission->delete());
        }
    }

    /** Task 3 staff admins had a flag, not a role. Runs only while nobody holds `super_admin`. */
    private function upgradeTask3Admins(Role $superAdmin): void
    {
        if ($superAdmin->users()->exists()) {
            return;
        }

        $admins = Staff::query()->where('admin', true)->orderBy('id')->lockForWrite()->get();

        foreach ($admins as $admin) {
            $before = $this->rolesOf($admin);
            $after = $before->concat([$superAdmin])->unique('id');
            $this->write(fn () => $this->syncStaffRoles($admin, $after));
            StaffAudit::record($admin, 'roles_changed', null, ['roles' => $this->names($before)], ['roles' => $this->names($after)]);
        }
    }

    /**
     * Console only: gives roles to a staff member without an acting person (the first admin, tests).
     *
     * @param  list<string>  $roleNames
     */
    public function assignFromConsole(Staff $target, array $roleNames): void
    {
        $this->assertConsole();

        DB::transaction(function () use ($target, $roleNames): void {
            SuperAdminFloor::lock();
            $before = $this->rolesOf($target);
            $roles = Role::query()->where('guard_name', self::GUARD)->whereIn('name', $roleNames)->get();

            if ($roles->count() !== count($roleNames)) {
                throw new LogicException('Seed the staff roles first (php artisan staff:seed-roles).');
            }

            $after = $before->merge($roles)->unique('id');
            $this->write(fn () => $this->syncStaffRoles($target, $after));
            StaffAudit::record($target, 'roles_changed', null, ['roles' => $this->names($before)], ['roles' => $this->names($after)]);
        });
    }

    /**
     * Sets a staff member's roles by removing and adding only the roles that change. Spatie's
     * syncRoles() detaches every role first, which would briefly take super_admin away from
     * someone who keeps it, and the database floor guard refuses that.
     *
     * @param  Collection<int, Role>  $after
     */
    private function syncStaffRoles(Staff $target, Collection $after): void
    {
        $current = $this->roleIdsOf($target);
        $afterIds = $after->map(fn (Role $role): int => (int) $role->getKey())->all();

        foreach ($after->reject(fn (Role $role): bool => in_array((int) $role->getKey(), $current, true)) as $role) {
            $target->assignRole($role);
        }

        foreach (array_diff($current, $afterIds) as $roleId) {
            $target->removeRole(Role::query()->findOrFail($roleId));
        }

        $target->unsetRelation('roles');
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private function syncPermissions(Role $role, array $before, array $after, ?Staff $by): void
    {
        sort($after);

        if ($before === $after) {
            return;
        }

        $models = Permission::query()->where('guard_name', self::GUARD)->whereIn('name', $after)->get();
        $this->write(fn () => $role->syncPermissions($models));
        StaffAudit::record($role, 'permissions_changed', $by, ['permissions' => $before], ['permissions' => $after]);
    }

    private function assertMayChange(Role $role, Staff $by): void
    {
        if ($role->isSuperAdmin()) {
            throw new StaffRoleRefused('The super admin role can’t be changed. It always holds every permission.');
        }

        if ($this->rolesOf($by)->contains('id', $role->getKey())) {
            throw new StaffRoleRefused('You can’t change a role you hold. Ask another admin.');
        }

        if ($role->permissions->pluck('name')->diff($this->permissionsOf($by))->isNotEmpty()) {
            throw new StaffRoleRefused('You can only change roles whose permissions you have yourself.');
        }
    }

    /** Acting for a client person is serious, so granting it (to a role, or a role to a person) needs a fresh code. Removing it never does. */
    private function assertActOnBehalfStepUp(int|string $target): void
    {
        if (! $this->stepUp->consume(self::GUARD, self::STEP_UP_ACT_ON_BEHALF, $target)) {
            throw new StaffRoleRefused('Enter a fresh code from your authenticator app to give the permission to act on behalf of a client person.');
        }
    }

    private function assertSuperAdminStepUp(Staff $by, Staff $target): void
    {
        if (! PanelAccess::isActiveSuperAdmin($by)) {
            throw new StaffRoleRefused('Only a super admin can make someone a super admin, or remove it.');
        }

        if (! $this->stepUp->consume(self::GUARD, self::STEP_UP_SUPER_ADMIN, $target->getKey())) {
            throw new StaffRoleRefused('Enter a fresh code from your authenticator app to change the super admin role.');
        }
    }

    /** Runs a pivot write with the scoped flag on (app listener) and the transaction-local database flag on (triggers). */
    private function write(Closure $write): void
    {
        $this->assertInTransaction();

        DB::select("select set_config('app.staff_roles_write', 'on', true)");
        self::$writing = true;

        try {
            $write();
        } finally {
            self::$writing = false;
        }

        // On failure the transaction rolls back, which also undoes the database flag.
        DB::select("select set_config('app.staff_roles_write', 'off', true)");
        DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
    }

    /**
     * Takes the staff-access lock (SuperAdminFloor::lock, the first lock in every role and staff
     * access change), then re-reads the actor and checks them under it. The actor must be the
     * person signed in on the staff guard: the one-time codes this action uses belong to that
     * person, and the audit row names them. Their permission is read from the database, not the
     * permission cache, so a permission removed a moment ago is already gone.
     */
    private function actor(Staff $by, string $permission): Staff
    {
        SuperAdminFloor::lock();

        $fresh = $by->is(Auth::guard(self::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveStaffWithMfa($fresh) || ! $this->permissionsOf($fresh)->contains($permission)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $fresh;
    }

    /** @return list<int> */
    private function roleIdsOf(Staff $staff): array
    {
        return $staff->roles()->where('guard_name', self::GUARD)->pluck('roles.id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /** @return Collection<int, Role> */
    public function rolesOf(Staff $staff): Collection
    {
        /** @var Collection<int, Role> */
        return $staff->roles()->with('permissions')->where('guard_name', self::GUARD)->get();
    }

    /** @return Collection<int, string> */
    public function permissionsOf(Staff $staff): Collection
    {
        return $this->rolesOf($staff)->flatMap(fn (Role $role) => $role->permissions->pluck('name'))->unique()->values();
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return list<string>
     */
    private function names(Collection $roles): array
    {
        return $roles->pluck('name')->sort()->values()->all();
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Role changes and their audit rows must be written in one transaction.');
        }
    }

    private function assertConsole(): void
    {
        if (! app()->runningInConsole()) {
            throw new AuthorizationException('Only the console can do that.');
        }
    }
}
