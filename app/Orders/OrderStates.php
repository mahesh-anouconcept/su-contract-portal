<?php

namespace App\Orders;

use App\Enums\OrderState;
use App\Lunar\Models\OrderLine;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only place an order's state is written. The lock order for every order action (plan
 * revision 1, shared with 12A) is: the staff actor, then the order row (lock()), then every
 * allowance account in ascending id. apply() runs under the order lock, checks the move against
 * OrderState's map, writes the state and one add-only log line (from, to, who, why), all in the
 * caller's transaction. The order row is the order's `order_details` row: one per order.
 *
 * Task 13A's OrderLines::lockForLine() must lock that same row first, so every path takes the
 * locks in the same order.
 */
final class OrderStates
{
    /** The moves 14 (shipping events) and 16 (ShipStation) make: only the system makes them. */
    private const SYSTEM_MOVES = [
        'approved>sent_to_shipstation', 'sent_to_shipstation>partially_shipped', 'sent_to_shipstation>shipped',
        'sent_to_shipstation>approved', 'partially_shipped>shipped', 'shipped>delivered',
    ];

    /** Locks the order's row for the rest of the transaction. Another contract's order is not found. */
    public function lock(int $orderId): OrderDetail
    {
        return OrderDetail::query()->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
    }

    /**
     * Moves a locked order to $to, or refuses if the map doesn't allow it. Callers hold the order
     * lock and are inside a transaction.
     */
    public function apply(OrderDetail $locked, OrderState $to, OrderActor $actor, ?string $reason = null): void
    {
        $from = $locked->state;

        if (! $from->canMoveTo($to)) {
            throw new OrderRefused("An order that is “{$from->label()}” can’t become “{$to->label()}”.");
        }

        $locked->forceFill(['state' => $to])->save();

        $change = new OrderStateChange;
        $change->forceFill([
            'order_id' => $locked->order_id,
            'from_state' => $from,
            'to_state' => $to,
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'actor_label' => $actor->label,
            'reason' => $reason === null ? null : mb_substr(trim($reason), 0, 500),
        ])->save();

        if ($to === OrderState::Delivered) {
            $this->stampDelivered($locked->order_id);
        }
    }

    /**
     * Writes the Sydney delivery date on every line of the order (the allowance cover window counts
     * from it). One save per line, so each change is audited.
     */
    private function stampDelivered(int $orderId): void
    {
        $day = CarbonImmutable::now('Australia/Sydney')->toDateString();

        foreach (OrderLine::query()->where('order_id', $orderId)->get() as $line) {
            $line->forceFill(['delivered_on' => $day])->save();
        }
    }

    /**
     * A shipping move reported by 14 or 16 (sent to ShipStation, shipped, delivered, or back to
     * approved after a ShipStation cancel). The same move twice changes nothing and returns false.
     * Approval, payment and the side exits have their own services and are refused here.
     */
    public function move(int $orderId, OrderState $to, OrderActor $actor, ?string $reason = null): bool
    {
        if ($actor->type !== OrderActor::SYSTEM) {
            throw new OrderRefused('Only the system reports shipping moves.');
        }

        return DB::transaction(function () use ($orderId, $to, $actor, $reason): bool {
            $locked = $this->lock($orderId);

            if ($locked->state === $to) {
                return false;
            }

            if (! in_array($locked->state->value.'>'.$to->value, self::SYSTEM_MOVES, true)) {
                throw new OrderRefused("An order that is “{$locked->state->label()}” can’t become “{$to->label()}” this way.");
            }

            $this->apply($locked, $to, $actor, $reason);

            return true;
        });
    }
}
