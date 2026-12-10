<?php

namespace App\Shipping;

use App\Emails\OrderEmails;
use App\Enums\OrderState;
use App\Lunar\Models\OrderLine;
use App\Models\Shipment;
use App\Models\ShipmentLine;
use App\Models\ShipStationDispatch;
use App\Orders\OrderActor;
use App\Orders\OrderStates;
use App\Shipping\Data\ShipStationShipment;
use Illuminate\Support\Facades\DB;

/**
 * Applies one ShipStation shipment to its order, inside the order's contract (ShipmentSync calls it
 * through ShipStationOrderLookup). One transaction, under the order lock:
 *
 * - A shipment seen before (its ShipStation id is unique) changes nothing.
 * - Every item must be one of the order's product lines (the `lineItemKey` is our line id) and must
 *   fit: shipped + cancelled + these units never go above the units ordered. Otherwise the whole
 *   shipment is kept as `skipped` with a note, staff are alerted once, and nothing else changes. A
 *   skipped shipment never blocks the sync.
 * - A line's `shipped` is recalculated as the sum of its shipment lines, never added to.
 * - All units shipped or cancelled: `Shipped` (and the shipped email). Some shipped: `PartiallyShipped`.
 * - A shipment voided after it was processed is marked and staff are alerted. It does NOT change
 *   `shipped` (which drives billing) and the order is not moved back: staff resolve it.
 */
final class ShipmentRecorder
{
    public const APPLIED = 'applied';

    public const SEEN = 'seen';

    public const SKIPPED = 'skipped';

    public const VOIDED = 'voided';

    public const IGNORED = 'ignored';

    public function __construct(
        private readonly OrderStates $states,
        private readonly OrderEmails $emails,
        private readonly ShippingAlerts $alerts,
    ) {}

    /** @return self::* */
    public function record(ShipStationShipment $shipment, ShipStationDispatch $dispatch): string
    {
        // A shipment voided before we ever processed it is ignored.
        if ($shipment->voided) {
            return self::IGNORED;
        }

        $problem = null;
        $outcome = DB::transaction(function () use ($shipment, $dispatch, &$problem): string {
            $locked = $this->states->lock($dispatch->order_id);

            if (Shipment::query()->where('shipstation_shipment_id', $shipment->shipmentId)->exists()) {
                return self::SEEN;
            }

            $units = $this->units($shipment, $dispatch->order_id, $problem);

            if ($problem === null && ! in_array($locked->state, [OrderState::SentToShipstation, OrderState::PartiallyShipped], true)) {
                $problem = "The order is {$locked->state->label()}, so it cannot take a shipment.";
            }

            $row = new Shipment;
            $row->forceFill([
                'order_id' => $dispatch->order_id,
                'shipstation_shipment_id' => $shipment->shipmentId,
                'carrier_code' => $shipment->carrierCode,
                'tracking_number' => $shipment->trackingNumber,
                'ship_date' => $shipment->shipDate,
                'status' => $problem === null ? Shipment::APPLIED : Shipment::SKIPPED,
                'problem' => $problem,
            ])->save();

            if ($problem !== null) {
                return self::SKIPPED;
            }

            foreach ($units as $lineId => $quantity) {
                $part = new ShipmentLine;
                $part->forceFill(['order_id' => $dispatch->order_id, 'shipment_id' => $row->id, 'order_line_id' => $lineId, 'quantity' => $quantity])->save();

                $line = OrderLine::query()->findOrFail($lineId);
                $line->forceFill(['shipped' => (int) ShipmentLine::query()->where('order_line_id', $lineId)->sum('quantity')])->save();
            }

            $this->moveOrder($dispatch->order_id, $shipment);

            return self::APPLIED;
        });

        if ($outcome === self::SKIPPED) {
            $this->alerts->raise('A shipment could not be applied to an order', [
                "Order #{$dispatch->order_id}: ShipStation shipment {$shipment->shipmentId} was kept but changed nothing.",
                (string) $problem,
                'Check the order on the Dispatch page.',
            ]);
        }

        return $outcome;
    }

    /**
     * A shipment voided in ShipStation. If we processed it, it is marked and staff are alerted once.
     *
     * @return self::*
     */
    public function voided(ShipStationShipment $shipment, ShipStationDispatch $dispatch): string
    {
        $outcome = DB::transaction(function () use ($shipment, $dispatch): string {
            $this->states->lock($dispatch->order_id);
            $row = Shipment::query()->where('shipstation_shipment_id', $shipment->shipmentId)->where('order_id', $dispatch->order_id)->first();

            if ($row === null || $row->status !== Shipment::APPLIED || $row->voided_at !== null) {
                return self::IGNORED;
            }

            $row->forceFill(['voided_at' => now()])->save();

            return self::VOIDED;
        });

        if ($outcome === self::VOIDED) {
            $this->alerts->raise('A shipment was voided after it was processed', [
                "Order #{$dispatch->order_id}: ShipStation shipment {$shipment->shipmentId} was voided.",
                'The units stay counted as shipped and the order was not changed. Check it on the Dispatch page.',
            ]);
        }

        return $outcome;
    }

    /**
     * The shipment's units by order line id, or a note about the first problem.
     *
     * @return array<int, int>
     */
    private function units(ShipStationShipment $shipment, int $orderId, ?string &$problem): array
    {
        $wanted = [];

        foreach ($shipment->items as $item) {
            if ($item['key'] === null || ! ctype_digit($item['key']) || $item['quantity'] < 1) {
                $problem = 'The shipment has an item that is not one of the order’s lines.';

                return [];
            }

            $wanted[(int) $item['key']] = ($wanted[(int) $item['key']] ?? 0) + $item['quantity'];
        }

        if ($wanted === []) {
            $problem = 'The shipment lists no items.';

            return [];
        }

        $lines = OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')->whereKey(array_keys($wanted))->get()->keyBy('id');

        foreach ($wanted as $lineId => $quantity) {
            $line = $lines->get($lineId);

            if ($line === null) {
                $problem = 'The shipment has an item that is not one of the order’s lines.';

                return [];
            }

            if ($line->shipped + $line->cancelled + $quantity > $line->quantity) {
                $problem = $line->cancelled > 0
                    ? 'The shipment has units that were already cancelled.'
                    : 'The shipment has more units than were ordered.';

                return [];
            }
        }

        return $wanted;
    }

    private function moveOrder(int $orderId, ShipStationShipment $shipment): void
    {
        $system = OrderActor::system('ShipStation shipment');
        $complete = OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')->get()
            ->every(fn (OrderLine $line): bool => $line->shipped + $line->cancelled >= $line->quantity);
        $target = $complete ? OrderState::Shipped : OrderState::PartiallyShipped;
        $order = $this->states->lock($orderId);

        $moved = ($order->state === OrderState::SentToShipstation || ($order->state === OrderState::PartiallyShipped && $complete))
            && $this->states->move($orderId, $target, $system, 'Shipment '.$shipment->shipmentId);

        if ($moved && $complete) {
            $this->emails->shipped($this->states->lock($orderId), (string) $shipment->carrierCode, (string) $shipment->trackingNumber);
        }
    }
}
