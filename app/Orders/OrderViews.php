<?php

namespace App\Orders;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Models\Membership;
use App\Models\OrderDetail;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which orders a client person may list. Every client order list starts here, so a screen never
 * builds its own filter. All queries run inside the current contract (the model's global scope).
 *
 * - mine: orders the person placed or that are for them.
 * - team: orders placed by, or for, people the person may see (see down, never sideways: 4B),
 *   and only with `orders.view-team`.
 */
final class OrderViews
{
    public function __construct(private readonly ClientAccess $access) {}

    /** @return Builder<OrderDetail> */
    public function mine(?Membership $me): Builder
    {
        $query = OrderDetail::query();

        if ($me === null || ! $me->isActive()) {
            return $query->whereIn('id', []);
        }

        return $query->where(fn (Builder $mine) => $mine
            ->where('buyer_membership_id', $me->getKey())
            ->orWhere('wearer_membership_id', $me->getKey()));
    }

    /** @return Builder<OrderDetail> */
    public function team(?Membership $me): Builder
    {
        $query = OrderDetail::query();
        $ids = $this->visibleIds($me, ClientPermissions::VIEW_ORDERS);

        if ($ids === []) {
            return $query->whereIn('id', []);
        }

        return $query->where(fn (Builder $team) => $team
            ->whereIn('buyer_membership_id', $ids)
            ->orWhereIn('wearer_membership_id', $ids));
    }

    /**
     * Orders FOR people this person may see, for reports (`reports.view`). Only the wearer counts,
     * so a report never shows a branch the person may not see.
     *
     * @return Builder<OrderDetail>
     */
    public function forReports(?Membership $me): Builder
    {
        $ids = $this->visibleIds($me, ClientPermissions::VIEW_REPORTS);

        return $ids === [] ? OrderDetail::query()->whereIn('id', []) : OrderDetail::query()->where(fn (Builder $mine) => $mine
            ->whereIn('wearer_membership_id', $ids)
            ->orWhere('wearer_membership_id', $me?->getKey()));
    }

    /**
     * The people this person may see, empty unless they hold $permission and are active.
     *
     * @return list<int>
     */
    public function visibleIds(?Membership $me, string $permission): array
    {
        if ($me === null || ! $me->isActive() || ! $this->access->can($me, $permission)) {
            return [];
        }

        return $this->access->visibleTo($me)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }
}
