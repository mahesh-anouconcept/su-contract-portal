<?php

namespace App\Payments;

use App\Models\OrderDetail;
use App\Orders\CheckoutSessions;
use Stripe\StripeClient;

/**
 * Cancels the order's Stripe payment intent when the order is cancelled or expires. An intent that
 * is already cancelled is left alone. One that has already succeeded is never cancelled: the
 * late-payment path (OrderPayments) refunds it.
 */
final class CancelsPaymentIntent implements CheckoutSessions
{
    public function __construct(private StripeClient $stripe) {}

    public function expire(int $orderId): void
    {
        $intentId = OrderDetail::query()->where('order_id', $orderId)->value('payment_intent_id');

        if (! is_string($intentId) || $intentId === '') {
            return;
        }

        $intent = $this->stripe->paymentIntents->retrieve($intentId);

        if (in_array($intent->status, ['succeeded', 'canceled'], true)) {
            return;
        }

        $this->stripe->paymentIntents->cancel($intentId, null, ['idempotency_key' => IdempotencyKey::for("cancel-{$intentId}")]);
    }
}
