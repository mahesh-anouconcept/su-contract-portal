<?php

namespace App\Orders;

/** Until task 13A builds order lines, an order has none. */
final class NoPlacedLines implements PlacedLines
{
    public function ofOrder(int $orderId): array
    {
        return [];
    }
}
