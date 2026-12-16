<?php

namespace App\Orders;

use App\ContractEngine\ClientIdentity;
use App\Enums\FieldShowsOn;
use App\Lunar\Models\OrderAddress;
use App\Models\OrderDetail;
use App\Support\ContractContext;

/**
 * The plain values of an order's packing slip, read inside the order's contract and shown escaped.
 * A packing slip carries no prices or payment details: it goes in the parcel. It shows what to pack,
 * who it is for, where it goes and the contract's own fields marked "Packing slip".
 */
final class PackingSlipData
{
    public function __construct(private readonly PlacedLines $lines, private readonly ContractContext $context) {}

    /**
     * @return array{order_id: int, contract: string, placed_on: string, person: string, placed_by: string, ship_to: list<string>, lines: list<array{label: string, quantity: int}>, fields: list<array{label: string, value: string}>}
     */
    public function for(OrderDetail $order): array
    {
        $order->loadMissing(['buyer.user', 'wearer.user']);
        $address = OrderAddress::query()->where('order_id', $order->order_id)->where('type', 'shipping')->first();

        return [
            'order_id' => $order->order_id,
            'contract' => app(ClientIdentity::class)->legalName($this->context->contract()),
            'placed_on' => (string) $order->created_at?->timezone('Australia/Sydney')->format('j M Y'),
            'person' => (string) $order->wearer?->user?->name,
            'placed_by' => (string) $order->buyer?->user?->name,
            'ship_to' => $address === null ? [] : array_values(array_filter([
                $address->company_name, $address->first_name, $address->line_one, $address->line_two,
                trim("{$address->city} {$address->state} {$address->postcode}"),
            ], fn (mixed $part): bool => is_string($part) && trim($part) !== '')),
            'lines' => collect($this->lines->ofOrder($order->order_id))
                ->filter(fn (PlacedLine $line): bool => $line->type === 'product' && $line->quantity - $line->cancelled > 0)
                ->map(fn (PlacedLine $line): array => ['label' => $line->label, 'quantity' => $line->quantity - $line->cancelled])->values()->all(),
            'fields' => $order->fieldsShownOn(FieldShowsOn::PackingSlip),
        ];
    }
}
