<?php

namespace App\Orders;

use App\Enums\Payer;
use App\Models\OrderDetail;
use App\Models\RefundRequest;

/**
 * Writes the card refunds an order change causes (task 14 sends them to Stripe, using the row id
 * as the idempotency key). Always called inside the transaction of the change that causes it,
 * under the order lock, so the refund is saved with the change or not at all.
 *
 * A refund is keyed to its cause (the exit, cancellation or edit event): a retry of the same
 * cause is refused, a later partial cancellation of the same line is a new cause. The total
 * requested for a line never goes above what the card paid for it.
 */
final class RefundRequests
{
    public function __construct(private readonly PlacedLines $lines) {}

    public function request(OrderDetail $locked, PlacedLine $line, string $cause, int $cents): RefundRequest
    {
        // Trust the saved line, never the caller's copy: it must be a line of this order.
        $line = collect($this->lines->ofOrder($locked->order_id))->first(fn (PlacedLine $saved): bool => $saved->id === $line->id)
            ?? throw new OrderRefused('That item isn’t part of this order.');

        if ($line->payer !== Payer::Employee) {
            throw new OrderRefused('Only a line the person paid by card can be refunded.');
        }

        if ($locked->card_paid_at === null) {
            throw new OrderRefused('Nothing was paid by card for this order.');
        }

        if ($cents < 1) {
            throw new OrderRefused('A refund must be at least one cent.');
        }

        $existing = RefundRequest::query()->where('order_line_id', $line->id)->get();

        if ($existing->contains(fn (RefundRequest $refund): bool => $refund->cause === $cause)) {
            throw new OrderRefused('This refund has already been requested.');
        }

        if ($existing->sum('amount_cents') + $cents > $line->lineTotalCents) {
            throw new OrderRefused('That would refund more than was paid for this item.');
        }

        $refund = new RefundRequest;
        $refund->forceFill([
            'order_id' => $locked->order_id,
            'order_line_id' => $line->id,
            'cause' => $cause,
            'amount_cents' => $cents,
            'status' => 'pending',
        ])->save();

        return $refund;
    }
}
