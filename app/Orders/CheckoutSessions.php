<?php

namespace App\Orders;

/**
 * What happens at Stripe when an order is cancelled or expires. App\Payments\CancelsPaymentIntent implements it.
 */
interface CheckoutSessions
{
    /** Cancels the order's open payment intent, if any. Safe to call twice. */
    public function expire(int $orderId): void;
}
