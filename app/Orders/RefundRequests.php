<?php

namespace App\Orders;

use App\Enums\Payer;
use App\Enums\RefundStatus;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use Illuminate\Support\Facades\DB;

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

        // Pending, sent and done count. A failed one counts only once staff recorded how it was repaid instead.
        $counted = $existing->filter(fn (RefundRequest $refund): bool => $refund->status !== RefundStatus::Failed || $refund->alternative_refund_recorded_at !== null);

        if ($counted->sum('amount_cents') + $cents > $line->lineTotalCents) {
            throw new OrderRefused('That would refund more than was paid for this item.');
        }

        $refund = new RefundRequest;
        $refund->forceFill([
            'order_id' => $locked->order_id,
            'order_line_id' => $line->id,
            'cause' => $cause,
            'amount_cents' => $cents,
        ])->save();

        return $refund;
    }

    /**
     * Staff record how a failed refund was repaid instead (a bank transfer reference). It counts
     * against the line's cap from now on. The caller (11A) checks the staff permission first.
     */
    public function recordAlternativeRefund(int $refundRequestId, string $reference): RefundRequest
    {
        return DB::transaction(function () use ($refundRequestId, $reference): RefundRequest {
            $request = RefundRequest::query()->whereKey($refundRequestId)->lockForUpdate()->firstOrFail();

            if ($request->status !== RefundStatus::Failed || $request->alternative_refund_recorded_at !== null) {
                throw new OrderRefused('Only a failed refund without a recorded alternative can take one.');
            }

            $reference = trim($reference);
            if ($reference === '' || mb_strlen($reference) > 120) {
                throw new OrderRefused('Write the bank transfer reference, up to 120 characters.');
            }

            // It counts against the line again: refuse in words, before the database's own cap does.
            $others = (int) RefundRequest::query()->where('order_line_id', $request->order_line_id)->whereKeyNot($request->id)
                ->where(fn ($counted) => $counted->where('status', '<>', RefundStatus::Failed)->orWhereNotNull('alternative_refund_recorded_at'))
                ->sum('amount_cents');
            $paid = 0;

            foreach ($this->lines->ofOrder($request->order_id) as $line) {
                if ($line->id === $request->order_line_id) {
                    $paid = $line->lineTotalCents;
                }
            }

            if ($others + $request->amount_cents > $paid) {
                throw new OrderRefused('That would refund more than was paid for this item.');
            }

            $request->forceFill(['alternative_refund_reference' => $reference, 'alternative_refund_recorded_at' => now()])->save();

            return $request;
        });
    }
}
