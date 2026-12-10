<?php

namespace App\Orders;

/**
 * The saved lines of an order, implemented by SavedOrderLines (task 13A). Always the current
 * contract only.
 */
interface PlacedLines
{
    /**
     * Called inside the caller's transaction, after the order row is locked.
     *
     * @return list<PlacedLine>
     */
    public function ofOrder(int $orderId): array;
}
