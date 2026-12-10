<?php

namespace App\Auth;

use App\Audit\StaffAudit;
use App\Models\Contract;
use App\Models\StaffContractAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The only way a staff member's contract access changes (Task 11A). Only an active super admin who
 * is signed in on the staff guard may change it, and the permission is checked again. Everything runs
 * in one transaction under the staff-access lock, through Eloquent, with one audit row holding the
 * before and after sets (each row written also has its own audit row).
 *
 * An archived contract can still be granted: access is about who may see it, not its status.
 */
final class StaffContractGrants
{
    public const PERMISSION = 'Update:StaffContractAccess';

    public const CREATE_PERMISSION = 'Create:Contract';

    /**
     * @param  list<int>  $contractIds  ignored (and cleared) when $limited is false
     */
    public function set(Staff $target, bool $limited, array $contractIds, Staff $by): void
    {
        $contractIds = array_values(array_unique(array_map('intval', $contractIds)));

        DB::transaction(function () use ($target, $limited, $contractIds, $by): void {
            SuperAdminFloor::lock();
            $by = $this->authorize($by);
            $target = Staff::query()->whereKey($target->getKey())->lockForUpdate()->firstOrFail();

            if ($target->is($by)) {
                throw new StaffRoleRefused('You can’t change your own contract access. Ask another super admin.');
            }

            if ($limited && Contract::query()->whereKey($contractIds)->count() !== count($contractIds)) {
                throw new StaffRoleRefused('One of the chosen contracts no longer exists. Reload the page and try again.');
            }

            $wasLimited = (bool) ($target->getAttribute('contracts_limited') ?? true);
            $existing = StaffContractAccess::query()->where('staff_id', $target->getKey())->orderBy('id')->get();
            $before = $existing->pluck('contract_id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
            $wanted = $limited ? collect($contractIds)->sort()->values()->all() : [];

            if ($wasLimited === $limited && $before === $wanted) {
                return;
            }

            if ($wasLimited !== $limited) {
                $target->forceFill(['contracts_limited' => $limited])->save();
            }

            foreach ($existing as $row) {
                if (! in_array((int) $row->contract_id, $wanted, true)) {
                    $row->delete();
                }
            }

            foreach ($wanted as $contractId) {
                if (! in_array($contractId, $before, true)) {
                    $access = new StaffContractAccess;
                    $access->forceFill(['staff_id' => $target->getKey(), 'contract_id' => $contractId, 'granted_by' => $by->getKey()])->save();
                }
            }

            StaffAudit::record($target, 'contract_access_changed', $by,
                ['contracts_limited' => $wasLimited, 'contracts' => $before],
                ['contracts_limited' => $limited, 'contracts' => $wanted]);
        });
    }

    /**
     * A limited staff member who has just created a contract (holding `Create:Contract`) may see it,
     * so the page they are sent to opens. Only the person signed in, only a contract created in this
     * request, only for themselves; audited like any other change. Others are never given access here.
     */
    public function grantToCreator(Contract $contract, Staff $by): void
    {
        if (! $contract->wasRecentlyCreated) {
            throw new StaffRoleRefused('Only a contract created just now can be given to its creator.');
        }

        DB::transaction(function () use ($contract, $by): void {
            SuperAdminFloor::lock();
            $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

            if ($fresh === null || ! PanelAccess::isActiveStaffWithMfa($fresh) || ! app(StaffRoles::class)->permissionsOf($fresh)->contains(self::CREATE_PERMISSION)) {
                throw new AuthorizationException('You don’t have permission to do that.');
            }

            if (StaffContracts::seesAll($fresh) || StaffContractAccess::query()->where('staff_id', $fresh->getKey())->where('contract_id', $contract->getKey())->exists()) {
                return;
            }

            $before = StaffContracts::ids($fresh) ?? [];
            $access = new StaffContractAccess;
            $access->forceFill(['staff_id' => $fresh->getKey(), 'contract_id' => $contract->getKey(), 'granted_by' => $fresh->getKey()])->save();

            StaffAudit::record($fresh, 'contract_access_changed', $fresh,
                ['contracts_limited' => true, 'contracts' => $before],
                ['contracts_limited' => true, 'contracts' => [...$before, $contract->getKey()]]);
        });
    }

    /** The signed-in person, re-read: an active super admin with MFA who holds the permission. */
    private function authorize(Staff $by): Staff
    {
        $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveSuperAdmin($fresh) || ! app(StaffRoles::class)->permissionsOf($fresh)->contains(self::PERMISSION)) {
            throw new AuthorizationException('Only a super admin can change which contracts staff may see.');
        }

        return $fresh;
    }
}
