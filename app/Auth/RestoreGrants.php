<?php

namespace App\Auth;

use App\Models\StaffRestoreGrant;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Who besides super admins may pass the `restore.any` gate. `restore.any` is never a stored
 * permission; it is decided here and in LunarPanelServiceProvider's gate definition.
 *
 * Grants are created and revoked only here, by the active super admin signed in on the staff
 * guard, with their fresh one-time code (StepUp, actions `grant-restore` and `revoke-restore`).
 * The database refuses any other write to the grants table (a transaction-local flag set here). Each restore operation (a later task)
 * then also asks for its own fresh code.
 */
final class RestoreGrants
{
    public const STEP_UP_GRANT = 'grant-restore';

    public const STEP_UP_REVOKE = 'revoke-restore';

    public function __construct(private readonly StepUp $stepUp) {}

    /** The `restore.any` gate: an active super admin, or active staff with MFA holding a grant. */
    public static function allows(mixed $user): bool
    {
        return PanelAccess::isActiveSuperAdmin($user)
            || (PanelAccess::isActiveStaffWithMfa($user)
                && StaffRestoreGrant::query()->active()->where('staff_id', $user->getKey())->exists());
    }

    public static function holds(Staff $staff): bool
    {
        return StaffRestoreGrant::query()->active()->where('staff_id', $staff->getKey())->exists();
    }

    public function grant(Staff $target, Staff $by): void
    {
        DB::transaction(function () use ($target, $by): void {
            $by = $this->authorize($by, $target, self::STEP_UP_GRANT);
            $target = Staff::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if (! PanelAccess::isActiveStaffWithMfa($target)) {
                throw new StaffRoleRefused('Only active staff with an authenticator app set up can be allowed to restore.');
            }

            if (self::holds($target)) {
                throw new StaffRoleRefused('This person can already restore.');
            }

            $this->write(fn () => StaffRestoreGrant::query()->create(['staff_id' => $target->getKey(), 'granted_by' => $by->getKey()]));
        });
    }

    public function revoke(Staff $target, Staff $by): void
    {
        DB::transaction(function () use ($target, $by): void {
            $by = $this->authorize($by, $target, self::STEP_UP_REVOKE);
            $grant = StaffRestoreGrant::query()->active()->where('staff_id', $target->getKey())->lockForUpdate()->first();

            if ($grant === null) {
                throw new StaffRoleRefused('This person isn’t allowed to restore.');
            }

            $this->write(fn () => $grant->forceFill(['revoked_at' => now(), 'revoked_by' => $by->getKey()])->save());
        });
    }

    /** Runs a grants-table write with the transaction-local database flag on. */
    private function write(Closure $write): void
    {
        DB::select("select set_config('app.restore_grants_write', 'on', true)");
        $write();
        DB::select("select set_config('app.restore_grants_write', 'off', true)");
    }

    /** Under the staff-access lock: the signed-in person, re-read, must be an active super admin. */
    private function authorize(Staff $by, Staff $target, string $action): Staff
    {
        SuperAdminFloor::lock();
        $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveSuperAdmin($fresh)) {
            throw new StaffRoleRefused('Only a super admin can change who may restore.');
        }

        if ($target->is($by)) {
            throw new StaffRoleRefused('Super admins can already restore. Choose someone else.');
        }

        if (! $this->stepUp->consume(StaffRoles::GUARD, $action, $target->getKey())) {
            throw new StaffRoleRefused('Enter a fresh code from your authenticator app to change who may restore.');
        }

        return $fresh;
    }
}
