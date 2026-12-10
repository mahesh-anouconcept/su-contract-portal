<?php

namespace App\Orders;

/**
 * Where the person pays the card part of an order. Task 14 (Stripe) implements it; until then
 * NoCardPayments is bound and the confirmation page says payment is not open yet.
 */
interface CardPayments
{
    /** The address to send the signed-in buyer to so they can pay for this order, or null if card payment isn't open yet. */
    public function startUrl(int $orderId): ?string;
}
