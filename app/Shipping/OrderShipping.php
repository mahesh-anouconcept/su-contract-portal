<?php

namespace App\Shipping;

use App\Lunar\Models\OrderLine;
use App\Models\Shipment;

/**
 * What an order screen shows about shipping, read inside the current contract (another contract's
 * order is not found): each shipment with its tracking number and link, and for each product line
 * the units shipped and cancelled. Every value is plain text for escaped output.
 *
 * @phpstan-type ShipmentRow array{date: string, carrier: string, tracking: string, url: string|null, units: int, note: string|null}
 * @phpstan-type LineRow array{label: string, quantity: int, shipped: int, cancelled: int}
 */
final class OrderShipping
{
    /**
     * @return array{shipments: list<ShipmentRow>, lines: list<LineRow>}
     */
    public function for(int $orderId): array
    {
        $shipments = [];

        foreach (Shipment::query()->with('lines')->where('order_id', $orderId)->where('status', Shipment::APPLIED)->orderBy('id')->get() as $shipment) {
            $shipments[] = [
                'date' => $shipment->ship_date?->format('j M Y') ?? '',
                'carrier' => $shipment->carrier_code === null ? '' : ucwords(str_replace('_', ' ', $shipment->carrier_code)),
                'tracking' => (string) $shipment->tracking_number,
                'url' => TrackingLink::for($shipment->carrier_code, $shipment->tracking_number),
                'units' => (int) $shipment->lines->sum('quantity'),
                'note' => $shipment->voided_at === null ? null : 'Voided in ShipStation after it was processed',
            ];
        }

        $lines = OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')->orderBy('id')->get()
            ->map(fn (OrderLine $line): array => [
                'label' => (string) $line->description,
                'quantity' => $line->quantity,
                'shipped' => $line->shipped,
                'cancelled' => $line->cancelled,
            ])->values()->all();

        return ['shipments' => $shipments, 'lines' => $lines];
    }
}
