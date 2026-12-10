<?php

namespace App\Orders;

use LogicException;

/** Until task 14 builds Stripe payments, no session exists to expire, and none can be asked about. */
final class NoCheckoutSessions implements CheckoutSessions
{
    public function expire(int $orderId): void {}

    public function statusOf(int $orderId): string
    {
        throw new LogicException('Stripe payments arrive with task 14.');
    }
}
