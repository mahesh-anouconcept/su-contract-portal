<?php

namespace App\Shipping;

use App\Enums\OrderState;
use App\Models\Contract;
use App\Models\OrderDetail;
use App\Models\Shipment;
use App\Orders\OrderActor;
use App\Orders\OrderStates;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves shipped orders to delivered (daily, 04:30 Sydney time). Task 15's BillableFrom reads this move.
 *
 * ShipStation's V1 API reports no delivery status, so there is no tracking confirmation to read.
 * An order counts as delivered DAYS whole calendar days after its last (applied) shipment's ship
 * date. Fable chose 10 days for the owner (11/12/2026); the billing cycle adds 14 or 30 days on top.
 * Dates are compared as Sydney calendar days, so a daylight-saving change never moves a day.
 */
final class DeliveredSweep
{
    public const DAYS = 10;

    public const TIMEZONE = 'Australia/Sydney';

    public function __construct(private readonly OrderStates $states, private readonly ContractContext $context, private readonly ShippingAlerts $alerts) {}

    /** Returns how many orders moved to delivered. */
    public function run(): int
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $moved = 0;

        foreach (Contract::query()->orderBy('id')->pluck('id') as $contractId) {
            $contract = Contract::query()->find($contractId);

            if ($contract !== null) {
                $moved += $this->context->run($contract, fn (): int => $this->sweepContract($today));
            }
        }

        return $moved;
    }

    private function sweepContract(CarbonImmutable $today): int
    {
        $moved = 0;

        foreach (OrderDetail::query()->where('state', OrderState::Shipped)->orderBy('id')->pluck('order_id') as $orderId) {
            $last = Shipment::query()->where('order_id', $orderId)->where('status', Shipment::APPLIED)->max('ship_date');

            if (! is_string($last)) {
                continue;
            }

            $due = CarbonImmutable::createFromFormat('Y-m-d', substr($last, 0, 10), self::TIMEZONE)?->startOfDay()->addDays(self::DAYS);

            if ($due !== null && $due->lte($today)) {
                try {
                    $moved += $this->states->move((int) $orderId, OrderState::Delivered, OrderActor::system('delivery sweep'), 'No tracking confirmation: '.self::DAYS.' days after the last shipment') ? 1 : 0;
                } catch (Throwable $failed) {
                    // One bad order must not stop the others. It is tried again on the next daily run.
                    report($failed);
                    Log::error('An order could not be moved to delivered.', ['order_id' => $orderId, 'message' => mb_substr($failed->getMessage(), 0, 300)]);

                    if (Cache::add("shipstation:delivered-failed:{$orderId}", true, now()->addHours(23))) {
                        $this->alerts->raise('An order could not be moved to delivered', [
                            "Order {$orderId} is due to be delivered but could not be moved. The sweep tries again each day.",
                            'Check the logs. This alert is sent at most once a day for the same order.',
                        ]);
                    }
                }
            }
        }

        return $moved;
    }
}
