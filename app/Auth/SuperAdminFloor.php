<?php

namespace App\Auth;

use App\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lunar\Admin\Models\Staff;

/**
 * At least two active super admins, always, once two exist (and never none).
 *
 * The database has the final say: triggers (migration 2026_12_09_165253) refuse any staff update or
 * delete, and any removal of the super_admin role, that would break the floor, whichever code path
 * writes it, under one fixed advisory lock. This class gives the same answer earlier, with a
 * readable message: assertCanLose() inside the role action (staff row locked first, then the
 * advisory lock, the same order as the triggers), and precheck() from the Staff model events.
 */
final class SuperAdminFloor
{
    public const MINIMUM = 2;

    /** Fixed key of the transaction-level advisory lock shared by every path that lowers the count. */
    public const LOCK_KEY = 4_104_001;

    /**
     * The staff-access lock: taken first in every transaction that changes roles, role
     * permissions, restore grants or a staff member's access (the database triggers take it too).
     * Held until the transaction ends, so these changes run one after the other.
     */
    public static function lock(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The staff-access lock is taken inside a transaction.');
        }

        DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
    }

    public static function assertCanLose(Staff $staff): void
    {
        if (DB::transactionLevel() === 0) {
            if (! self::counts($staff)) {
                return;
            }

            throw new LogicException('Changes that can lower the number of super admins must run in a transaction.');
        }

        self::lock();

        if (self::counts($staff) && self::activeCount() <= self::MINIMUM) {
            throw new StaffRoleRefused('At least two active super admins must remain. Make someone else a super admin first.');
        }
    }

    public static function activeCount(): int
    {
        return self::activeSuperAdmins()->count();
    }

    /** Is this person, as stored right now, an active super admin? */
    public static function counts(Staff $staff): bool
    {
        return $staff->exists && self::activeSuperAdmins()->whereKey($staff->getKey())->exists();
    }

    /**
     * Called from the Staff model's updating and deleting events: refuses, with a readable message,
     * a change that would make an active super admin stop counting while the floor is reached.
     * Reads the stored row, so a partly loaded model can't hide its state. Takes no lock: the
     * database trigger repeats the check under the lock when the write lands.
     */
    public static function precheck(Staff $staff, bool $deleting): void
    {
        $stored = Staff::withTrashed()->whereKey($staff->getKey())->first();

        if ($stored === null || ! self::counts($stored)) {
            return;
        }

        if (! $deleting && self::isActive([...$stored->getAttributes(), ...$staff->getDirty()])) {
            return;
        }

        if (self::activeCount() <= self::MINIMUM) {
            throw new StaffRoleRefused('At least two active super admins must remain. Make someone else a super admin first.');
        }
    }

    /** @param  array<string, mixed>  $attributes  raw stored attributes */
    private static function isActive(array $attributes): bool
    {
        return ($attributes['activated_at'] ?? null) !== null
            && ($attributes['deactivated_at'] ?? null) === null
            && ($attributes['deleted_at'] ?? null) === null
            && filled($attributes['app_authentication_secret'] ?? null);
    }

    /** @return Builder<Staff> */
    private static function activeSuperAdmins(): Builder
    {
        return Staff::query()
            ->whereNotNull('activated_at')
            ->whereNull('deactivated_at')
            ->whereNotNull('app_authentication_secret')
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', Role::SUPER_ADMIN)->where('guard_name', Role::GUARD));
    }
}
