<?php

namespace App\Shipping\Data;

/** One page of ShipStation shipments, and how many pages there are. */
final readonly class ShipmentPage
{
    /** @param  list<ShipStationShipment>  $shipments */
    public function __construct(public array $shipments, public int $pages) {}
}
