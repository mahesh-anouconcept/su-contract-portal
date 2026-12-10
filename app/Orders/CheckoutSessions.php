<?php

namespace App\Orders;

/**
 * The Stripe Checkout Session of an order. Task 14 implements it; 12B only asks.
 */
interface CheckoutSessions
{
    /** Expires the order's open session, if any. Safe to call twice. */
    public function expire(int $orderId): void;

    /** What Stripe says now: 'paid', 'open' or 'expired'. */
    public function statusOf(int $orderId): string;
}
