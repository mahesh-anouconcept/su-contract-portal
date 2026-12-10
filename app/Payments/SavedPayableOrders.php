<?php

namespace App\Payments;

use App\Enums\OrderPaymentPosition;
use App\Enums\OrderState;
use App\Lunar\Models\Transaction;
use App\Models\OrderDetail;
use App\Models\Scopes\ContractScope;
use App\Orders\OrderExits;
use App\Orders\OrderPayments;
use App\Orders\OrderStates;
use App\Payments\Data\OrderRef;
use App\Payments\Data\PayableOrder;
use App\Payments\Ports\PayableOrders;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;

/**
 * The real orders behind task 14's payment port. Every method but the stale list runs in the
 * contract's context and the caller's transaction, and takes the order row lock first (12A's
 * lock order). The payment itself is recorded once per intent (a database unique key) and then
 * handed to OrderPayments, which owns what a payment does to an order.
 */
final class SavedPayableOrders implements PayableOrders
{
    public function __construct(
        private readonly ContractContext $context,
        private readonly OrderStates $states,
        private readonly OrderPayments $payments,
        private readonly OrderExits $exits,
    ) {}

    public function lockForPayment(int $contractId, int $orderId): ?PayableOrder
    {
        if ($this->context->id() !== $contractId) {
            return null;
        }

        $locked = OrderDetail::query()->where('order_id', $orderId)->lockForUpdate()->first();

        if ($locked === null) {
            return null;
        }

        return new PayableOrder(
            id: $locked->order_id,
            contractId: $contractId,
            position: $this->positionOf($locked->state),
            cardTotalCents: (int) $locked->card_total_cents,
            paymentIntentId: $locked->payment_intent_id,
            awaitingPaymentSince: $locked->state === OrderState::AwaitingPayment && $locked->submitted_at !== null
                ? CarbonImmutable::instance($locked->submitted_at) : null,
        );
    }

    public function recordPaymentIntent(PayableOrder $order, string $intentId): void
    {
        $this->states->lock($order->id)->forceFill(['payment_intent_id' => $intentId])->save();
    }

    public function markPaid(PayableOrder $order, string $intentId, int $amountCents): void
    {
        $this->states->lock($order->id);

        $payment = new Transaction;
        $payment->forceFill([
            'contract_id' => $order->contractId,
            'order_id' => $order->id,
            'success' => true,
            'type' => 'capture',
            'driver' => 'stripe',
            'amount' => $amountCents,
            'reference' => $intentId,
            'status' => 'succeeded',
            'captured_at' => now(),
        ])->save();

        $this->payments->received($order->id);
    }

    public function expire(PayableOrder $order): void
    {
        $this->exits->expirePayment($order->id);
    }

    public function refundLatePayment(PayableOrder $order): void
    {
        $this->payments->received($order->id);
    }

    public function staleAwaitingPayment(CarbonImmutable $cutoff): array
    {
        // Read only and across contracts: the sweep locks and re-checks each order inside its own contract.
        return OrderDetail::withoutGlobalScope(ContractScope::class)
            ->where('state', OrderState::AwaitingPayment)
            ->where('submitted_at', '<', $cutoff)
            ->orderBy('id')
            ->get(['contract_id', 'order_id'])
            ->map(fn (OrderDetail $row): OrderRef => new OrderRef((int) $row->contract_id, (int) $row->order_id))
            ->all();
    }

    private function positionOf(OrderState $state): OrderPaymentPosition
    {
        return match (true) {
            $state === OrderState::AwaitingPayment => OrderPaymentPosition::AwaitingPayment,
            $state === OrderState::Draft, $state->isSideExit() => OrderPaymentPosition::Exited,
            default => OrderPaymentPosition::Paid,
        };
    }
}
