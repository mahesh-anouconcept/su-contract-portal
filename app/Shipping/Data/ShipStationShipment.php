<?php

namespace App\Shipping\Data;

/**
 * One shipment as ShipStation reports it. A line item with no key (not one of ours) has a null key.
 */
final readonly class ShipStationShipment
{
    /**
     * @param  list<array{key: string|null, quantity: int}>  $items
     */
    public function __construct(
        public int $shipmentId,
        public int $orderId,
        public string $orderKey,
        public ?string $trackingNumber,
        public ?string $carrierCode,
        public ?string $shipDate,
        public bool $voided,
        public array $items,
    ) {}
}
