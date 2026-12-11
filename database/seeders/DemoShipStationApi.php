<?php

namespace Database\Seeders;

use App\Shipping\Data\ShipmentPage;
use App\Shipping\Data\ShipStationShipment;
use App\Shipping\Ports\ShipStationApi;
use Carbon\CarbonImmutable;

/**
 * ShipStation for the demo seeder only: it accepts every order and gives back the shipments the seeder
 * hands it, so the real send and shipment poll run without any call to ShipStation.
 */
final class DemoShipStationApi implements ShipStationApi
{
    /** @var list<ShipStationShipment> the shipments the next poll finds */
    public array $shipments = [];

    /** The ShipStation order id is made from our own order number in the key (SU-12-1), so it is the same on every run. */
    public function saveOrder(array $order): int
    {
        return 8_000_000 + (int) explode('-', (string) $order['orderKey'])[1];
    }

    public function createdShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage
    {
        return new ShipmentPage($this->shipments, 1);
    }

    public function voidedShipments(string $storeId, CarbonImmutable $since, int $page): ShipmentPage
    {
        return new ShipmentPage([], 1);
    }
}
