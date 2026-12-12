<?php

namespace App\Auth;

use App\Models\ActingSession;
use App\Models\Audit;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\Scopes\ContractScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Lunar\Admin\Models\Staff;

/**
 * The staff screens' reader for acting sessions (Redesign R7). Nothing here writes. A session is
 * visible only to staff who may see its contract (StaffContracts), so another contract's session is
 * simply not found. On the contract-scope architecture test's allow-list.
 */
final class ActingSessions
{
    public function find(int $id, ?Staff $staff = null): ?ActingSession
    {
        $lift = fn ($relation) => $relation->withoutGlobalScope(ContractScope::class);
        $session = ActingSession::withoutGlobalScope(ContractScope::class)->with(['staff', 'contract', 'membership' => $lift, 'membership.role' => $lift, 'membership.user'])->find($id);

        return $session !== null && StaffContracts::allows($staff ?? StaffContracts::signedIn(), $session->contract_id) ? $session : null;
    }

    /**
     * The person's sessions in the last 90 days, newest first.
     *
     * @return Collection<int, ActingSession>
     */
    public function recentFor(Membership $person, ?Staff $staff = null): Collection
    {
        if (! StaffContracts::allows($staff ?? StaffContracts::signedIn(), (int) $person->contract_id)) {
            return new Collection;
        }

        return ActingSession::withoutGlobalScope(ContractScope::class)->with('staff')
            ->where('contract_id', $person->contract_id)->where('membership_id', $person->getKey())
            ->where('started_at', '>=', now()->subDays(90))->orderByDesc('started_at')->limit(10)->get();
    }

    /** The staff member who placed this order while acting for the person, or null when the person placed it. */
    public function placedByStaff(OrderDetail $order): ?string
    {
        $id = Audit::withoutGlobalScope(ContractScope::class)
            ->where('contract_id', $order->contract_id)->where('auditable_type', $order->getMorphClass())->where('auditable_id', $order->getKey())
            ->where('event', 'created')->whereNotNull('acting_staff_id')->value('acting_staff_id');
        $staff = $id === null ? null : Staff::query()->find($id);

        return $staff === null ? null : trim($staff->first_name.' '.$staff->last_name);
    }

    /**
     * What was recorded during the session, oldest first: the rows written for the person while the staff
     * member acted, from the start row to the end row.
     *
     * @return Collection<int, Audit>
     */
    public function timeline(ActingSession $session): Collection
    {
        return Audit::withoutGlobalScope(ContractScope::class)
            ->where('contract_id', $session->contract_id)
            ->where('acting_staff_id', $session->staff_id)
            ->where('user_type', (new User)->getMorphClass())->where('user_id', $session->user_id)
            ->where('auditable_type', '!=', $session->getMorphClass())
            ->where('created_at', '>=', $session->started_at->copy()->subSeconds(5))
            ->where('created_at', '<=', ($session->ended_at ?? $session->expires_at)->copy()->addSeconds(5))
            ->orderBy('id')->limit(500)->get();
    }
}
