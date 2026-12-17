<?php

namespace App\Orders;

use App\Allowances\OrderLineFacts;
use App\Allowances\OrderLines;
use App\Enums\Payer;
use App\Lunar\Models\OrderLine;
use App\Models\OrderDetail;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;

/**
 * The saved lines of the current contract's orders, for the allowance ledger (12A) and for
 * submission, exits and order screens (12B). Another contract's line is never found: the model is
 * contract-scoped. A line's order is the `order_details` row, and lockForLine() locks that row
 * first, so every path takes the locks in the same order (order, then allowance accounts).
 */
final class SavedOrderLines implements OrderLines, PlacedLines
{
    public function __construct(private readonly Container $container) {}

    /** @return list<PlacedLine> */
    public function ofOrder(int $orderId): array
    {
        return OrderLine::query()->where('order_id', $orderId)->orderBy('id')->get()
            ->map(fn (OrderLine $line): PlacedLine => self::placed($line))->values()->all();
    }

    public function lockForLine(int $lineId): ?OrderLineFacts
    {
        $found = OrderLine::query()->find($lineId);

        if ($found === null) {
            return null;
        }

        OrderDetail::query()->where('order_id', $found->order_id)->lockForWrite()->firstOrFail();
        $line = OrderLine::query()->findOrFail($lineId);

        return new OrderLineFacts(
            $line->id, $line->order_id, $line->membership_id, $line->product_id, $line->quantity, $line->shipped, $line->returned,
            $line->payer === Payer::Employer->value, $line->payer === Payer::Employee->value,
            $line->getRawOriginal('delivered_on') === null ? null : CarbonImmutable::parse((string) $line->getRawOriginal('delivered_on'), 'Australia/Sydney'),
            $line->unit_price,
        );
    }

    public function shipped(array $lineIds): array
    {
        return OrderLine::query()->whereKey($lineIds)->pluck('shipped', 'id')
            ->map(fn (mixed $shipped): int => (int) $shipped)->all();
    }

    public function coverUnits(OrderLineFacts $line, array $coverEntryIds): void
    {
        $order = OrderDetail::query()->where('order_id', $line->orderId)->lockForWrite()->firstOrFail();
        $saved = OrderLine::query()->findOrFail($line->id);
        $saved->forceFill(['employer_units' => $saved->employer_units + count($coverEntryIds)])->save();
        $placed = self::placed($saved);

        // One refund per covered unit, keyed to its cover entry: a retry of the same entry is refused.
        foreach ($coverEntryIds as $entryId) {
            $this->refunds()->request($order, $placed, "cover:{$entryId}", $saved->unit_price);
        }
    }

    private static function placed(OrderLine $line): PlacedLine
    {
        return new PlacedLine(
            $line->id, $line->membership_id, (int) $line->product_id, (string) $line->description, $line->quantity, $line->shipped,
            Payer::from($line->payer), $line->allowance_group_id, $line->unit_price, $line->total, $line->tax_total, $line->line_type, $line->cancelled, $line->over_limit,
        );
    }

    /** Resolved when needed: RefundRequests itself reads the saved lines, so asking for it in the constructor would loop. */
    private function refunds(): RefundRequests
    {
        return $this->container->make(RefundRequests::class);
    }
}
