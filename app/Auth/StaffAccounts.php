<?php

namespace App\Auth;

use App\Audit\StaffAudit;
use App\Models\Role;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Deactivating and reactivating staff. A deactivated person can't sign in, and every session they
 * already have is signed out on its next request, also after they are reactivated. Their roles and history stay, so reactivating restores them.
 *
 * You can't act on yourself, on a super admin unless you are one, or on anyone holding a
 * permission you don't have. Deactivating a super admin respects the two-super-admin floor
 * (enforced by the Staff model listener, under the floor's lock).
 */
final class StaffAccounts
{
    public function deactivate(Staff $target, Staff $by): void
    {
        $this->change($target, $by, now());
    }

    public function reactivate(Staff $target, Staff $by): void
    {
        $this->change($target, $by, null);
    }

    private function change(Staff $target, Staff $by, ?CarbonInterface $deactivatedAt): void
    {
        if (! PanelAccess::isActiveStaffWithMfa($by) || ! $by->is(Auth::guard(StaffRoles::GUARD)->user()) || ! $by->can('Update:Staff')) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        if ($target->is($by)) {
            throw new StaffRoleRefused('You can’t deactivate or reactivate yourself.');
        }

        DB::transaction(function () use ($target, $by, $deactivatedAt): void {
            $target = Staff::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();
            $roles = app(StaffRoles::class);

            if ($roles->rolesOf($target)->contains(fn (Role $role): bool => $role->isSuperAdmin()) && ! PanelAccess::isActiveSuperAdmin($by)) {
                throw new StaffRoleRefused('Only a super admin can deactivate or reactivate a super admin.');
            }

            if ($roles->permissionsOf($target)->diff($roles->permissionsOf($by))->isNotEmpty()) {
                throw new StaffRoleRefused('You can only deactivate or reactivate people whose permissions you have yourself.');
            }

            $before = $target->getRawOriginal('deactivated_at');

            if (($before === null) === ($deactivatedAt === null)) {
                throw new StaffRoleRefused($deactivatedAt === null ? 'This person is already active.' : 'This person is already deactivated.');
            }

            $target->forceFill(['deactivated_at' => $deactivatedAt, ...($deactivatedAt === null ? [] : ['sessions_revoked_at' => $deactivatedAt])])->save();

            StaffAudit::record($target, $deactivatedAt === null ? 'staff_reactivated' : 'staff_deactivated', $by,
                ['deactivated_at' => $before === null ? null : Carbon::parse($before)->toIso8601String()],
                ['deactivated_at' => $deactivatedAt?->toIso8601String()]);
        });
    }
}
