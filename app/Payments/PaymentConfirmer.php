<?php

namespace App\Payments;

use App\Enums\OrderPaymentPosition;
use App\Payments\Ports\PayableOrders;
use App\Payments\Ports\PaymentAlerts;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Confirms that a payment intent succeeded: the single place a payment turns into an order state
 * change, used by the webhook and by the sweep. The order is locked, the intent and amount are
 * checked against what the server expects, and only an order awaiting payment moves. A payment
 * for an order that already left by a side exit is refunded.
 */
final class PaymentConfirmer
{
    public const LATE_PAYMENT_CAUSE = 'late_payment';

    public function __construct(
        private PayableOrders $orders,
        private RefundRequests $refunds,
        private PaymentAlerts $alerts,
        private ContractContext $context,
    ) {}

    /** @return string the outcome, for the event ledger */
    public function confirm(int $orderId, string $intentId, int $amountReceived, string $currency): string
    {
        return DB::transaction(function () use ($orderId, $intentId, $amountReceived, $currency): string {
            $order = $this->orders->lockForPayment($this->context->id(), $orderId);

            if ($order === null) {
                return 'ignored:unknown_order';
            }

            if ($order->paymentIntentId !== $intentId) {
                $this->alerts->raise('payment_intent_mismatch', ['order_id' => $orderId, 'contract_id' => $order->contractId, 'payment_intent' => $intentId]);

                return 'ignored:intent_mismatch';
            }

            if ($order->position === OrderPaymentPosition::Paid) {
                return 'ignored:already_paid';
            }

            if ($currency !== PaymentIntentService::CURRENCY || $amountReceived !== $order->cardTotalCents) {
                // Money was taken that does not match what the server charged: refuse to confirm, and a person decides.
                // The sweep meets the same intent every minute: one alert per intent and amount, not one per run.
                if (Cache::add("payment-alert:amount-mismatch:{$intentId}:{$amountReceived}:{$currency}", true, now()->addDays(7))) {
                    $this->alerts->raise('payment_amount_mismatch', [
                        'order_id' => $orderId,
                        'contract_id' => $order->contractId,
                        'payment_intent' => $intentId,
                        'received_cents' => $amountReceived,
                        'expected_cents' => $order->cardTotalCents,
                    ]);
                }

                return 'refused:amount_mismatch';
            }

            if ($order->position === OrderPaymentPosition::AwaitingPayment) {
                $this->orders->markPaid($order, $intentId, $amountReceived);

                return 'processed:paid';
            }

            foreach ($this->orders->cardLines($order) as $line) {
                if ($line->cardCents > 0 && ! $this->refunds->exists($line->orderLineId, self::LATE_PAYMENT_CAUSE)) {
                    $this->refunds->request($order->id, $line->orderLineId, self::LATE_PAYMENT_CAUSE, $line->cardCents);
                }
            }

            return 'processed:late_payment_refund_requested';
        });
    }
}
