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
 * Every path that makes a super admin stop counting (removing the role, soft-delete, deactivation,
 * removing their app MFA, un-activating) calls assertCanLose() inside its transaction, before the
 * write. It takes one fixed Postgres advisory lock, so two such changes run one after the other and
 * the second sees the first's result. The lock is released when the transaction ends.
 */
final class SuperAdminFloor
{
    public const MINIMUM = 2;

    /** Fixed key of the transaction-level advisory lock shared by every path that lowers the count. */
    public const LOCK_KEY = 4_104_001;

    public static function assertCanLose(Staff $staff): void
    {
        if (DB::transactionLevel() === 0) {
            if (! self::counts($staff)) {
                return;
            }

            throw new LogicException('Changes that can lower the number of super admins must run in a transaction.');
        }

        DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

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
     * Does this pending change make an active super admin stop counting? Compares the stored
     * values with the unsaved ones. Holding the role is checked by assertCanLose().
     */
    public static function changeLosesAccess(Staff $staff): bool
    {
        $wasActive = $staff->getRawOriginal('activated_at') !== null
            && $staff->getRawOriginal('deactivated_at') === null
            && filled($staff->getRawOriginal('app_authentication_secret'));

        $staysActive = $staff->getAttribute('activated_at') !== null
            && $staff->getAttribute('deactivated_at') === null
            && filled($staff->getAttributes()['app_authentication_secret'] ?? null);

        return $wasActive && ! $staysActive;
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
