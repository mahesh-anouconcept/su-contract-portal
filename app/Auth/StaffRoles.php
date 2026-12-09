<?php

namespace App\Auth;

use App\Audit\StaffAudit;
use App\Models\Permission;
use App\Models\Role;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lunar\Admin\Models\Staff;
use Spatie\Permission\PermissionRegistrar;

/**
 * The only way staff roles and role permissions change. Every change:
 * - follows the grant rules: you can only give (or take away) what you hold yourself, nobody
 *   changes their own roles or a role they hold, `super_admin` can't be edited, and only a super
 *   admin with a fresh one-time code (StepUp, action `grant-super-admin`) adds or removes it;
 * - runs in one transaction with one audit row holding the before and after sets;
 * - is the only writer the pivot tables accept (a scoped flag here, a listener on Spatie's events,
 *   and database triggers refuse every other attach or detach);
 * - clears Spatie's permission cache after commit.
 */
final class StaffRoles
{
    public const GUARD = 'staff';

    public const STEP_UP_SUPER_ADMIN = 'grant-super-admin';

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
        $this->authorize($by, 'Update:Staff');

        DB::transaction(fn () => $this->applyRoles($target, $roleIds, $by));
    }

    /**
     * The grant rules and the write, for a caller already authorised and inside a transaction
     * (setRoles, and inviting a new staff member).
     *
     * @param  list<int>  $roleIds
     */
    public function applyRoles(Staff $target, array $roleIds, Staff $by): void
    {
        $this->assertInTransaction();

        if ($target->is($by)) {
            throw new StaffRoleRefused('You can’t change your own roles. Ask another admin.');
        }

        $target = Staff::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
        $before = $this->rolesOf($target);
        $requested = Role::query()->with('permissions')->where('guard_name', self::GUARD)->whereKey($roleIds)->get();

        if ($requested->count() !== count(array_unique($roleIds))) {
            throw new StaffRoleRefused('One of the chosen roles no longer exists. Reload the page and try again.');
        }

        $changed = $requested->diff($before)->merge($before->diff($requested));

        if ($changed->isEmpty()) {
            return;
        }

        $held = $this->permissionsOf($by);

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

        $this->write(fn () => $target->syncRoles($requested));

        StaffAudit::record($target, 'roles_changed', $by, ['roles' => $this->names($before)], ['roles' => $this->names($requested)]);
    }

    /**
     * Creates a role, or changes an existing role's name, description and permissions.
     *
     * @param  list<string>  $permissions
     */
    public function saveRole(?Role $role, string $name, ?string $description, array $permissions, Staff $by): Role
    {
        $this->authorize($by, $role === null ? 'Create:Role' : 'Update:Role');

        return DB::transaction(function () use ($role, $name, $description, $permissions, $by): Role {
            if ($role !== null) {
                $role = Role::query()->with('permissions')->whereKey($role->getKey())->lockForUpdate()->firstOrFail();
                $this->assertMayChange($role, $by);
            }

            if ($name === Role::SUPER_ADMIN) {
                throw new StaffRoleRefused('That name is reserved for the super admin role.');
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
            $role ??= new Role(['guard_name' => self::GUARD]);
            $role->fill(['name' => $name, 'description' => $description])->save();

            $this->syncPermissions($role, $before, $permissions, $by);

            return $role;
        });
    }

    public function deleteRole(Role $role, Staff $by): void
    {
        $this->authorize($by, 'Delete:Role');

        DB::transaction(function () use ($role, $by): void {
            $role = Role::query()->with('permissions')->whereKey($role->getKey())->lockForUpdate()->firstOrFail();
            $this->assertMayChange($role, $by);

            $holders = $role->users()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

            StaffAudit::record($role, 'role_deleted', $by,
                ['name' => $role->name, 'permissions' => $role->permissions->pluck('name')->sort()->values()->all(), 'holders' => $holders],
                []);

            $this->write(fn () => $role->delete());
        });
    }

    /**
     * Console only (deploys, the first-admin command, tests): creates every registry permission,
     * gives `super_admin` all of them, and creates the templates if they don't exist. Idempotent.
     */
    public function seedRoles(): void
    {
        $this->assertConsole();

        DB::transaction(function (): void {
            foreach (StaffPermissions::names() as $name) {
                Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => self::GUARD]);
            }

            $superAdmin = Role::query()->with('permissions')->firstOrCreate(
                ['name' => Role::SUPER_ADMIN, 'guard_name' => self::GUARD],
                ['description' => 'Holds every permission. It can’t be edited, so someone can always manage the portal.'],
            );
            $before = $superAdmin->permissions->pluck('name')->sort()->values()->all();
            $this->syncPermissions($superAdmin, $before, StaffPermissions::names(), null);

            foreach (self::TEMPLATES as $name => $description) {
                Role::query()->firstOrCreate(['name' => $name, 'guard_name' => self::GUARD], ['description' => $description]);
            }
        });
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
            $before = $this->rolesOf($target);
            $roles = Role::query()->where('guard_name', self::GUARD)->whereIn('name', $roleNames)->get();

            if ($roles->count() !== count($roleNames)) {
                throw new LogicException('Seed the staff roles first (php artisan staff:seed-roles).');
            }

            $after = $before->merge($roles)->unique('id');
            $this->write(fn () => $target->syncRoles($after));
            StaffAudit::record($target, 'roles_changed', null, ['roles' => $this->names($before)], ['roles' => $this->names($after)]);
        });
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

    private function authorize(Staff $by, string $permission): void
    {
        if (! PanelAccess::isActiveStaffWithMfa($by) || ! $by->can($permission)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }

    /** @return Collection<int, Role> */
    private function rolesOf(Staff $staff): Collection
    {
        /** @var Collection<int, Role> */
        return $staff->roles()->with('permissions')->where('guard_name', self::GUARD)->get();
    }

    /** @return Collection<int, string> */
    private function permissionsOf(Staff $staff): Collection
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
