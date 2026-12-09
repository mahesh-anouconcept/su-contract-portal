<?php

namespace App\Auth;

use App\Models\StaffRestoreGrant;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Who besides super admins may pass the `restore.any` gate. `restore.any` is never a stored
 * permission; it is decided here and in LunarPanelServiceProvider's gate definition.
 *
 * Grants are created and revoked only by an active super admin with a fresh one-time code
 * (StepUp, actions `grant-restore` and `revoke-restore`). Each restore operation (a later task)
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
        $this->authorize($by, $target, self::STEP_UP_GRANT);

        if (! PanelAccess::isActiveStaffWithMfa($target)) {
            throw new StaffRoleRefused('Only active staff with an authenticator app set up can be allowed to restore.');
        }

        DB::transaction(function () use ($target, $by): void {
            Staff::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if (self::holds($target)) {
                throw new StaffRoleRefused('This person can already restore.');
            }

            StaffRestoreGrant::query()->create(['staff_id' => $target->getKey(), 'granted_by' => $by->getKey()]);
        });
    }

    public function revoke(Staff $target, Staff $by): void
    {
        $this->authorize($by, $target, self::STEP_UP_REVOKE);

        DB::transaction(function () use ($target, $by): void {
            $grant = StaffRestoreGrant::query()->active()->where('staff_id', $target->getKey())->lockForUpdate()->first();

            if ($grant === null) {
                throw new StaffRoleRefused('This person isn’t allowed to restore.');
            }

            $grant->forceFill(['revoked_at' => now(), 'revoked_by' => $by->getKey()])->save();
        });
    }

    private function authorize(Staff $by, Staff $target, string $action): void
    {
        if (! PanelAccess::isActiveSuperAdmin($by)) {
            throw new StaffRoleRefused('Only a super admin can change who may restore.');
        }

        if ($target->is($by)) {
            throw new StaffRoleRefused('Super admins can already restore. Choose someone else.');
        }

        if (! $this->stepUp->consume(StaffRoles::GUARD, $action, $target->getKey())) {
            throw new StaffRoleRefused('Enter a fresh code from your authenticator app to change who may restore.');
        }
    }
}
