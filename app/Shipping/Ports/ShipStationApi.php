<?php

namespace App\Shipping\Ports;

use App\Shipping\Data\ShipmentPage;
use Carbon\CarbonImmutable;

/**
 * What the portal needs from ShipStation (API V1). The real one is HttpShipStationApi; tests use
 * FakeShipStationApi. Both throw ShipStationRateLimited on a 429 and ShipStationFailed on any
 * other failure, so a caller never sees a raw HTTP error.
 */
interface ShipStationApi
{
    /**
     * Creates the order, or updates the one with the same orderKey. Returns ShipStation's order id.
     *
     * @param  array<string, mixed>  $order  a ShipStation order body (orderKey, orderNumber, items, ...)
     */
    public function saveOrder(array $order): int;

    /**
     * One page of the store's shipments created since $since (ascending), with their items.
     */
    public function createdShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage;

    /**
     * One page of the store's shipments voided since $since, with their items.
     */
    public function voidedShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage;
}
