<?php

namespace App\Orders;

/** Until 13A binds the real one, no session exists to expire. */
final class NoCheckoutSessions implements CheckoutSessions
{
    public function expire(int $orderId): void {}
}
