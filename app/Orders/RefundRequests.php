<?php

namespace App\Orders;

use App\Enums\Payer;
use App\Enums\RefundStatus;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
    public function __construct(private readonly PlacedLines $lines, private readonly OrderStates $states) {}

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
        $counted = $existing->filter(fn (RefundRequest $refund): bool => $this->counts($refund));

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

    /** What can still be refunded for a saved line: its total minus every refund that counts, never below 0. */
    public function remainingCents(PlacedLine $line): int
    {
        $counted = RefundRequest::query()->where('order_line_id', $line->id)->get()
            ->filter(fn (RefundRequest $refund): bool => $this->counts($refund))->sum('amount_cents');

        return max(0, $line->lineTotalCents - (int) $counted);
    }

    /**
     * Staff record how a failed refund was repaid instead (a bank transfer reference). It counts
     * against the line's cap from now on. The caller (11A) checks the staff permission first.
     */
    public function recordAlternativeRefund(int $refundRequestId, string $reference): RefundRequest
    {
        return DB::transaction(function () use ($refundRequestId, $reference): RefundRequest {
            // Lock order everywhere: the order first, then its refund row; the sender does the same.
            $orderId = RefundRequest::query()->whereKey($refundRequestId)->value('order_id');
            if ($orderId === null) {
                throw (new ModelNotFoundException)->setModel(RefundRequest::class, [$refundRequestId]);
            }

            $this->states->lock((int) $orderId);
            $request = RefundRequest::query()->whereKey($refundRequestId)->lockForUpdate()->firstOrFail();

            if ($request->status !== RefundStatus::Failed || $request->alternative_refund_recorded_at !== null) {
                throw new OrderRefused('Only a failed refund without a recorded alternative can take one.');
            }

            $reference = trim($reference);
            if ($reference === '' || mb_strlen($reference) > 120) {
                throw new OrderRefused('Write the bank transfer reference, up to 120 characters.');
            }

            // The line may have been asked for again while this one was failed: it must still fit what the card paid.
            $line = collect($this->lines->ofOrder($request->order_id))->first(fn (PlacedLine $saved): bool => $saved->id === $request->order_line_id)
                ?? throw new OrderRefused('That item isn’t part of this order.');

            $others = RefundRequest::query()->where('order_line_id', $request->order_line_id)->whereKeyNot($request->id)->get()
                ->filter(fn (RefundRequest $refund): bool => $this->counts($refund));

            if ($others->sum('amount_cents') + $request->amount_cents > $line->lineTotalCents) {
                throw new OrderRefused('That would refund more than was paid for this item.');
            }

            $request->forceFill(['alternative_refund_reference' => $reference, 'alternative_refund_recorded_at' => now()])->save();

            return $request;
        });
    }

    /** Pending, sent and done count. A failed one counts only once staff recorded how it was repaid instead. */
    private function counts(RefundRequest $refund): bool
    {
        return $refund->status !== RefundStatus::Failed || $refund->alternative_refund_recorded_at !== null;
    }
}
