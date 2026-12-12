<?php

namespace App\Auth;

use App\Models\Contract;
use App\Models\StaffContractPin;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Lunar\Admin\Models\Staff;

/**
 * The contracts a staff member pinned to the sidebar (Redesign R2b). A pin is a shortcut, never access: pinning
 * needs the contract in the person's own list (StaffContracts), and the list shows a pin only while that is still
 * true, so a contract taken away from a person disappears from their sidebar. Every write goes through the audited
 * model, one row at a time, for the person's own pins only.
 */
final class StaffPins
{
    /** The most contracts one person may pin; the Figma sidebar holds a short list. */
    public const LIMIT = 8;

    /**
     * The pinned contracts the person may still see, oldest pin first.
     *
     * @return Collection<int, Contract>
     */
    public function contracts(?Staff $staff = null): Collection
    {
        $staff ??= StaffContracts::signedIn();

        if ($staff === null || ! PanelAccess::isActiveStaff($staff)) {
            return new Collection;
        }

        $order = StaffContractPin::query()->where('staff_id', $staff->getKey())->orderBy('id')->pluck('contract_id')->map(fn (mixed $id): int => (int) $id)->all();

        return StaffContracts::query($staff)->whereKey($order)->get()->sortBy(fn (Contract $contract): int => (int) array_search((int) $contract->id, $order, true))->values();
    }

    public function isPinned(Staff $staff, Contract $contract): bool
    {
        return StaffContractPin::query()->where('staff_id', $staff->getKey())->where('contract_id', $contract->getKey())->exists();
    }

    /** @throws AuthorizationException when the contract is not one the person may see, or the list is full */
    public function pin(Staff $staff, Contract $contract): void
    {
        $this->authorize($staff, $contract);

        if ($this->isPinned($staff, $contract)) {
            return;
        }

        if (StaffContractPin::query()->where('staff_id', $staff->getKey())->count() >= self::LIMIT) {
            throw new AuthorizationException('You can pin up to '.self::LIMIT.' contracts. Unpin one first.');
        }

        (new StaffContractPin)->forceFill(['staff_id' => $staff->getKey(), 'contract_id' => $contract->getKey()])->save();
    }

    /** Unpinning stays possible after access is lost, so a stale pin can always be cleared. */
    public function unpin(Staff $staff, Contract $contract): void
    {
        StaffContractPin::query()->where('staff_id', $staff->getKey())->where('contract_id', $contract->getKey())->get()
            ->each(fn (StaffContractPin $pin): ?bool => $pin->delete());
    }

    private function authorize(Staff $staff, Contract $contract): void
    {
        if (! PanelAccess::isActiveStaff($staff) || ! StaffContracts::allows($staff, (int) $contract->getKey())) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }
}
