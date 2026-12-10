<?php

namespace App\Orders;

/**
 * The saved lines of an order. Task 13A implements it over its order lines; until then
 * NoPlacedLines is bound and tests use Tests\Support\StubPlacedLines. Always the current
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
