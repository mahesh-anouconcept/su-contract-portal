<?php

namespace App\Shipping;

use App\Allowances\StaffActor;
use App\Enums\OrderState;
use App\Lunar\Models\OrderAddress;
use App\Lunar\Models\OrderLine;
use App\Models\Contract;
use App\Models\OrderDetail;
use App\Models\ShipStationDispatch;
use App\Orders\OrderActor;
use App\Orders\OrderRefused;
use App\Orders\OrderStates;
use App\Shipping\Ports\ShipStationApi;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Country;

/**
 * Sends approved orders to ShipStation (every minute) and keeps the dispatch record.
 *
 * - The ShipStation order key is SU-{order}-{batch}: sending again updates the same ShipStation order.
 * - Each line carries our line id as its `lineItemKey`, so a shipment names the lines it covers.
 * - The order becomes `sent_to_shipstation` only after ShipStation accepted it, in one transaction
 *   with the dispatch record, under the order lock. A crash between the call and the save sends the
 *   same key again on the next run: one ShipStation order.
 * - Missing settings skip the step. A 429 stops the run; the next run goes on. Any other failure is
 *   kept on the dispatch (a short note) and retried, a little later each time.
 */
final class ShipStationOrders
{
    /** Orders sent in one run, so the run and the shipment poll stay inside ShipStation's call limit. */
    public const BATCH = 20;

    public const FIRST_BATCH = 1;

    public const RESEND_PERMISSION = 'Resend:Shipment';

    public function __construct(
        private readonly ShipStationApi $api,
        private readonly ShipStationSettings $settings,
        private readonly OrderStates $states,
        private readonly ContractContext $context,
        private readonly ShipStationOrderLookup $lookup,
    ) {}

    /**
     * Sends approved orders in every contract. Returns how many were accepted by ShipStation.
     */
    public function pushApproved(): int
    {
        if (! $this->settings->isReady()) {
            return 0;
        }

        $sent = 0;
        $budget = self::BATCH;

        try {
            foreach (Contract::query()->orderBy('id')->pluck('id') as $contractId) {
                $contract = Contract::query()->find($contractId);

                if ($contract === null || $budget < 1) {
                    continue;
                }

                $this->context->run($contract, function () use (&$sent, &$budget): void {
                    foreach ($this->due($budget) as $orderId) {
                        $budget--;
                        $sent += $this->push($orderId) ? 1 : 0;
                    }
                });
            }
        } catch (ShipStationRateLimited $limited) {
            Log::info('ShipStation asked us to slow down; the next run goes on.', ['seconds' => $limited->retryAfterSeconds]);
        }

        return $sent;
    }

    /**
     * Staff with `Resend:Shipment` send an order again now: an approved order that failed or waits, or
     * a sent order (the same key, so ShipStation updates it). The person is re-read, and must see the
     * dispatch's contract.
     *
     * @throws OrderRefused
     */
    public function resend(int $dispatchId, Staff $by): void
    {
        $staff = StaffActor::assert($by, self::RESEND_PERMISSION);
        $dispatch = $this->lookup->dispatch($dispatchId, $staff) ?? throw new OrderRefused('That order was not found.');
        $contract = Contract::query()->find($dispatch->contract_id) ?? throw new OrderRefused('That order was not found.');

        $this->context->run($contract, function () use ($dispatch, $staff): void {
            StaffActor::assert($staff, self::RESEND_PERMISSION);

            if (! $this->settings->isReady()) {
                throw new OrderRefused('ShipStation is not set up yet (API key, secret and store id).');
            }

            try {
                $accepted = $this->push($dispatch->order_id);
            } catch (ShipStationRateLimited) {
                throw new OrderRefused('ShipStation asked us to slow down. Try again in a minute.');
            }

            if (! $accepted) {
                $note = ShipStationDispatch::query()->whereKey($dispatch->id)->value('last_error');

                throw new OrderRefused(is_string($note) && $note !== '' ? "Not sent: {$note}" : 'This order cannot be sent in its current state.');
            }
        });
    }

    /**
     * Sends one approved order (inside its contract), or sends a sent order again to update it.
     * Returns true when ShipStation accepted it. A failure is kept on the dispatch and returns false.
     *
     * @throws ShipStationRateLimited
     */
    public function push(int $orderId): bool
    {
        $storeId = $this->settings->storeId();

        if ($storeId === null || ! $this->settings->isReady()) {
            return false;
        }

        $dispatch = $this->dispatchFor($orderId);
        $order = OrderDetail::query()->where('order_id', $orderId)->firstOrFail();

        if (! in_array($order->state, [OrderState::Approved, OrderState::SentToShipstation], true)) {
            return false;
        }

        try {
            $shipStationId = $this->api->saveOrder($this->payload($order, $dispatch->order_key, $storeId, 'awaiting_shipment'));
        } catch (ShipStationRateLimited $limited) {
            throw $limited;
        } catch (ShipStationFailed|OrderNotShippable $failed) {
            $this->fail($dispatch, $failed->getMessage());

            return false;
        }

        DB::transaction(function () use ($orderId, $dispatch, $shipStationId, $storeId): void {
            $locked = $this->states->lock($orderId);
            $fresh = ShipStationDispatch::query()->whereKey($dispatch->id)->lockForUpdate()->firstOrFail();
            $fresh->forceFill([
                'shipstation_order_id' => $shipStationId,
                'store_id' => $storeId,
                'status' => ShipStationDispatch::SENT,
                'attempts' => $fresh->attempts + 1,
                'last_error' => null,
                'sent_at' => $fresh->sent_at ?? now(),
            ])->save();

            if ($locked->state === OrderState::Approved) {
                $this->states->apply($locked, OrderState::SentToShipstation, OrderActor::system('ShipStation dispatch'), 'Sent to ShipStation');
            } elseif (! in_array($locked->state, [OrderState::SentToShipstation, OrderState::PartiallyShipped], true)) {
                // Cancelled while the call was in flight: take the new ShipStation order back.
                DB::afterCommit(fn () => $this->cancelRemaining($orderId));
            }
        });

        return true;
    }

    /**
     * Cancels the ShipStation order's unshipped rest (inside its contract), after our own cancel has
     * been saved. Best effort: ShipStation may refuse (an order cannot change once shipped), and a
     * shipment that still arrives is refused by the sync (units already cancelled).
     */
    public function cancelRemaining(int $orderId): void
    {
        $storeId = $this->settings->storeId();
        $dispatch = ShipStationDispatch::query()->where('order_id', $orderId)->where('batch', self::FIRST_BATCH)->first();

        if ($storeId === null || ! $this->settings->isReady() || $dispatch === null || $dispatch->status !== ShipStationDispatch::SENT) {
            return;
        }

        try {
            $order = OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
            $this->api->saveOrder($this->payload($order, $dispatch->order_key, $storeId, 'cancelled'));
        } catch (ShipStationRateLimited|ShipStationFailed|OrderNotShippable $failed) {
            Log::warning('ShipStation was not told to cancel the rest of an order.', ['order' => $orderId, 'reason' => $failed->getMessage()]);
        }
    }

    /**
     * The order ids to send in the current contract: approved orders, never tried or past their retry wait.
     *
     * @return list<int>
     */
    private function due(int $limit): array
    {
        $due = [];

        foreach (OrderDetail::query()->where('state', OrderState::Approved)->orderBy('id')->limit($limit * 3)->get(['order_id']) as $order) {
            $dispatch = ShipStationDispatch::query()->where('order_id', $order->order_id)->where('batch', self::FIRST_BATCH)->first();

            // A failed order waits one more minute after each failure (up to half an hour).
            if ($dispatch !== null && $dispatch->status === ShipStationDispatch::FAILED && $dispatch->updated_at?->gt(now()->subMinutes(min($dispatch->attempts, 30)))) {
                continue;
            }

            $due[] = $order->order_id;

            if (count($due) >= $limit) {
                break;
            }
        }

        return $due;
    }

    private function dispatchFor(int $orderId): ShipStationDispatch
    {
        $found = ShipStationDispatch::query()->where('order_id', $orderId)->where('batch', self::FIRST_BATCH)->first();

        if ($found !== null) {
            return $found;
        }

        $dispatch = new ShipStationDispatch;
        $dispatch->forceFill([
            'order_id' => $orderId,
            'batch' => self::FIRST_BATCH,
            'order_key' => ShipStationDispatch::keyFor($orderId, self::FIRST_BATCH),
        ])->save();

        return $dispatch;
    }

    private function fail(ShipStationDispatch $dispatch, string $why): void
    {
        $dispatch->forceFill([
            'status' => ShipStationDispatch::FAILED,
            'attempts' => $dispatch->attempts + 1,
            'last_error' => mb_substr($why, 0, 300),
        ])->save();
    }

    /**
     * The ShipStation order body. Money is for ShipStation's customs fields only (dollars); the
     * portal's own amounts stay in cents.
     *
     * @return array<string, mixed>
     *
     * @throws OrderNotShippable
     */
    private function payload(OrderDetail $order, string $orderKey, string $storeId, string $status): array
    {
        $address = OrderAddress::query()->where('order_id', $order->order_id)->where('type', 'shipping')->first();

        if ($address === null) {
            throw new OrderNotShippable('The order has no delivery address.');
        }

        $items = [];

        foreach (OrderLine::query()->where('order_id', $order->order_id)->where('line_type', 'product')->orderBy('id')->get() as $line) {
            $items[] = [
                'lineItemKey' => (string) $line->id,
                'sku' => (string) $line->identifier,
                'name' => mb_substr((string) $line->description, 0, 200),
                'quantity' => $line->quantity,
                'unitPrice' => round($line->unit_price / 100, 2),
            ];
        }

        if ($items === []) {
            throw new OrderNotShippable('The order has nothing to ship.');
        }

        $name = trim($address->first_name.' '.$address->last_name);
        $recipient = [
            'name' => $name === '' ? 'Recipient' : $name,
            'company' => $address->company_name,
            'street1' => $address->line_one,
            'street2' => $address->line_two,
            'city' => $address->city,
            'state' => $address->state,
            'postalCode' => $address->postcode,
            'country' => Country::query()->whereKey($address->country_id)->value('iso2') ?? 'AU',
            'phone' => $address->contact_phone,
        ];

        return [
            'orderNumber' => (string) $order->order_id,
            'orderKey' => $orderKey,
            'orderDate' => $order->created_at?->toIso8601String(),
            'orderStatus' => $status,
            'billTo' => $recipient,
            'shipTo' => $recipient,
            'items' => $items,
            'advancedOptions' => ['storeId' => (int) $storeId],
        ];
    }
}
