<?php

namespace App\Orders;

/** Until task 14 builds card payment, an order waiting for payment has no payment link. */
final class NoCardPayments implements CardPayments
{
    public function startUrl(int $orderId): ?string
    {
        return null;
    }
}
