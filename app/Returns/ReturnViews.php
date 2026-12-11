<?php

namespace App\Returns;

use App\Auth\ClientPermissions;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Orders\OrderViews;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which returns a client person may list. Every client list starts here, inside the current contract
 * (the model's global scope), and reaches returns only through the person's own order lists
 * (OrderViews), so a return of an order the person cannot see is never listed.
 *
 * - mine: returns of orders the person placed or that are for them.
 * - team: returns of orders placed by, or for, people the person may see (see down, never sideways),
 *   and only with `orders.view-team` or `orders.request-returns`.
 */
final class ReturnViews
{
    public function __construct(private readonly OrderViews $orders) {}

    /** @return Builder<OrderReturn> */
    public function mine(?Membership $me): Builder
    {
        return OrderReturn::query()->whereIn('order_id', $this->orders->mine($me)->select('order_details.order_id'));
    }

    /** @return Builder<OrderReturn> */
    public function team(?Membership $me): Builder
    {
        $ids = array_values(array_unique([
            ...$this->orders->visibleIds($me, ClientPermissions::VIEW_ORDERS),
            ...$this->orders->visibleIds($me, ClientPermissions::REQUEST_RETURNS),
        ]));

        if ($ids === []) {
            return OrderReturn::query()->whereIn('id', []);
        }

        return OrderReturn::query()->whereIn('order_id', OrderDetail::query()->select('order_details.order_id')->where(fn (Builder $team) => $team
            ->whereIn('buyer_membership_id', $ids)
            ->orWhereIn('wearer_membership_id', $ids)));
    }

    /** One return this person may see (mine or team), or null. */
    public function find(?Membership $me, int $returnId): ?OrderReturn
    {
        return $this->mine($me)->whereKey($returnId)->first() ?? $this->team($me)->whereKey($returnId)->first();
    }
}
