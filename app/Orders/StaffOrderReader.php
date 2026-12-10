<?php

namespace App\Orders;

use App\Auth\StaffContracts;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use App\Models\Scopes\ContractScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lunar\Admin\Models\Staff;

/**
 * The one place that reads orders and people across contracts (Task 11A), for staff. It lifts the
 * contract scope on the main query, then limits that query to the contracts the staff member may see
 * (StaffContracts), so a limited person never gets another contract's row: a limited person with no
 * contracts gets none. It is on the contract-scope architecture test's allow-list.
 *
 * Related records are loaded by name, relation by relation, each with the scope lifted. They belong
 * to the same contract as the order (composite foreign keys), and are reached only through an order
 * that passed the limit. A relation a developer adds and forgets to list here still carries the
 * scope, and with no contract set it throws instead of reading: it fails closed.
 *
 * Nothing here writes. Actions on an order run inside that order's own contract (ContractContext).
 */
final class StaffOrderReader
{
    /**
     * Orders in the contracts the person may see, with the delivery time (the earliest log row
     * that moved the order to delivered) and the people and contract version loaded.
     *
     * @return Builder<OrderDetail>
     */
    public function orders(?Staff $staff = null): Builder
    {
        $delivered = OrderStateChange::query()
            ->withoutGlobalScope(ContractScope::class)
            ->select('created_at')
            ->whereColumn('order_state_changes.order_id', 'order_details.order_id')
            ->where('to_state', 'delivered')
            ->orderBy('created_at')->orderBy('id')
            ->limit(1);

        $query = OrderDetail::query()
            ->withoutGlobalScope(ContractScope::class)
            ->select('order_details.*')
            ->selectSub($delivered, 'delivered_at')
            ->with([
                'contract',
                'buyer' => $this->unscoped(...),
                'buyer.user',
                'wearer' => $this->unscoped(...),
                'wearer.user',
                'version' => fn (Relation $relation) => $relation->withoutGlobalScope(ContractScope::class)->select(['id', 'contract_id', 'snapshot']),
            ]);

        return $this->limit($query, $staff, 'order_details.contract_id');
    }

    /** One order the person may see, or null. Another contract's order is simply not found. */
    public function order(int $orderId, ?Staff $staff = null): ?OrderDetail
    {
        return $this->orders($staff)->where('order_details.order_id', $orderId)->first();
    }

    /**
     * People (memberships) in the contracts the person may see, with the contract, user and account.
     *
     * @return Builder<Membership>
     */
    public function memberships(?Staff $staff = null): Builder
    {
        $query = Membership::query()
            ->withoutGlobalScope(ContractScope::class)
            ->select('contract_user.*')
            ->with(['contract', 'user', 'account' => $this->unscoped(...), 'role' => $this->unscoped(...)]);

        return $this->limit($query, $staff, 'contract_user.contract_id');
    }

    public function membership(int $membershipId, ?Staff $staff = null): ?Membership
    {
        return $this->memberships($staff)->where('contract_user.id', $membershipId)->first();
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function limit(Builder $query, ?Staff $staff, string $column): Builder
    {
        $ids = StaffContracts::ids($staff ?? StaffContracts::signedIn());

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    private function unscoped(Relation $relation): void
    {
        $relation->withoutGlobalScope(ContractScope::class);
    }
}
