<?php

namespace App\Orders;

use App\Auth\StaffContracts;
use App\Enums\OrderState;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use App\Models\Scopes\ContractScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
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

        $lift = fn ($relation) => $relation->withoutGlobalScope(ContractScope::class);
        $query = OrderDetail::query()
            ->withoutGlobalScope(ContractScope::class)
            ->select('order_details.*')
            ->selectSub($delivered, 'delivered_at')
            ->with([
                'contract',
                'buyer' => $lift,
                'buyer.user',
                'wearer' => $lift,
                'wearer.user',
                'lines' => fn ($relation) => $relation->withoutGlobalScope(ContractScope::class)->where('payer', 'employer')->where(fn ($units) => $units->where('cancelled', '>', 0)->orWhere('returned', '>', 0)),
                'version' => fn ($relation) => $relation->withoutGlobalScope(ContractScope::class)->select(['id', 'contract_id', 'snapshot']),
            ]);

        return $this->limit($query, $staff, 'order_details.contract_id');
    }

    /**
     * The orders desk's filters, shared by the table and the export so both show the same orders.
     * Each adds one condition to a query that is already limited to the contracts the person may see.
     *
     * @param  Builder<OrderDetail>  $orders
     * @return Builder<OrderDetail>
     */
    public function filtered(Builder $orders, mixed $contractId, mixed $state): Builder
    {
        if (is_numeric($contractId)) {
            $orders->where('order_details.contract_id', (int) $contractId);
        }

        $chosen = OrderState::tryFrom((string) $state);

        return $chosen === null ? $orders : $orders->where('order_details.state', $chosen->value);
    }

    /**
     * Narrows a reader query to orders whose number matches, or whose buyer or wearer's name or email
     * contains the words typed. One grouped condition, added after the contract limit, so a search can
     * never widen what the person may see. Names are read from the users table by a sub-query.
     *
     * @param  Builder<OrderDetail>  $orders
     * @return Builder<OrderDetail>
     */
    public function matching(Builder $orders, string $term): Builder
    {
        $term = trim(mb_substr($term, 0, 100));

        if ($term === '') {
            return $orders;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';
        $people = Membership::query()->withoutGlobalScope(ContractScope::class)->select('contract_user.id')
            ->whereIn('contract_user.user_id', User::query()->select('users.id')
                ->where(fn (Builder $user) => $user->whereLike('users.name', $like)->orWhereLike('users.email', $like)));
        $number = ltrim($term, '#');

        return $orders->where(function (Builder $match) use ($number, $people): void {
            if (ctype_digit($number) && strlen($number) < 18) {
                $match->where('order_details.order_id', (int) $number);
            }

            $match->orWhereIn('order_details.wearer_membership_id', $people)->orWhereIn('order_details.buyer_membership_id', $people);
        });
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
        $lift = fn ($relation) => $relation->withoutGlobalScope(ContractScope::class);
        $query = Membership::query()
            ->withoutGlobalScope(ContractScope::class)
            ->select('contract_user.*')
            ->with(['contract', 'user', 'account' => $lift, 'role' => $lift]);

        return $this->limit($query, $staff, 'contract_user.contract_id');
    }

    /**
     * Narrows a people query to those whose name or email contains the words typed (one grouped
     * condition, added after the contract limit).
     *
     * @param  Builder<Membership>  $people
     * @return Builder<Membership>
     */
    public function matchingPeople(Builder $people, string $term): Builder
    {
        $term = trim(mb_substr($term, 0, 100));

        if ($term === '') {
            return $people;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return $people->whereIn('contract_user.user_id', User::query()->select('users.id')
            ->where(fn (Builder $user) => $user->whereLike('users.name', $like)->orWhereLike('users.email', $like)));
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
}
