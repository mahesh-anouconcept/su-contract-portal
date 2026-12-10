<?php

namespace App\Payments;

use App\Enums\RefundStatus;
use App\Models\RefundRequest;
use App\Payments\Ports\PayableOrders;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;

/**
 * Creates refund requests. The caller (a side exit, a cancellation, a return, cover, or staff)
 * has already decided who may refund; this checks the money rules under the order lock.
 */
final class RefundRequests
{
    public function __construct(private PayableOrders $orders, private ContractContext $context) {}

    /**
     * @throws RefundRefused when the line is not on the order, the cause was already used for this line,
     *                       or the total requested would pass what the card paid on the line
     */
    public function request(int $orderId, int $orderLineId, string $cause, int $amountCents): RefundRequest
    {
        return DB::transaction(function () use ($orderId, $orderLineId, $cause, $amountCents): RefundRequest {
            if ($amountCents < 1) {
                throw new RefundRefused('A refund must be at least 1 cent.');
            }

            if (preg_match('/^[a-z0-9_:.-]{1,60}$/', $cause) !== 1) {
                throw new RefundRefused('The refund cause is not valid.');
            }

            $order = $this->orders->lockForPayment($this->context->id(), $orderId)
                ?? throw new RefundRefused("Order [{$orderId}] is not in this contract.");

            if ($order->paymentIntentId === null) {
                throw new RefundRefused("Order [{$orderId}] was never charged by card.");
            }

            $paid = $this->orders->cardCentsForLine($order, $orderLineId)
                ?? throw new RefundRefused("Line [{$orderLineId}] is not on order [{$orderId}].");

            if ($this->exists($orderLineId, $cause)) {
                throw new RefundRefused("Line [{$orderLineId}] already has a refund for cause [{$cause}].");
            }

            if ($this->countedCents($orderLineId) + $amountCents > $paid) {
                throw new RefundRefused("Refunds on line [{$orderLineId}] would pass the {$paid} cents paid.");
            }

            return RefundRequest::query()->create([
                'order_id' => $order->id,
                'order_line_id' => $orderLineId,
                'cause' => $cause,
                'amount_cents' => $amountCents,
                'payment_intent_id' => $order->paymentIntentId,
            ]);
        });
    }

    public function exists(int $orderLineId, string $cause): bool
    {
        return RefundRequest::query()->where('order_line_id', $orderLineId)->where('cause', $cause)->exists();
    }

    /** Pending, sent and done count; failed counts only once staff recorded the other way it was repaid. */
    private function countedCents(int $orderLineId): int
    {
        return (int) RefundRequest::query()
            ->where('order_line_id', $orderLineId)
            ->where(function ($q): void {
                $q->whereIn('status', [RefundStatus::Pending->value, RefundStatus::Sent->value, RefundStatus::Done->value])
                    ->orWhere(function ($q): void {
                        $q->where('status', RefundStatus::Failed->value)->whereNotNull('alternative_refund_recorded_at');
                    });
            })
            ->sum('amount_cents');
    }

    /**
     * Staff record how a failed refund was repaid instead (a bank transfer reference). It counts
     * against the cap from now on. The caller (11A) checks the staff permission first.
     */
    public function recordAlternativeRefund(int $refundRequestId, string $reference): RefundRequest
    {
        return DB::transaction(function () use ($refundRequestId, $reference): RefundRequest {
            $request = RefundRequest::query()->whereKey($refundRequestId)->lockForUpdate()->firstOrFail();

            if ($request->status !== RefundStatus::Failed || $request->alternative_refund_recorded_at !== null) {
                throw new RefundRefused('Only a failed refund without a recorded alternative can take one.');
            }

            $reference = trim($reference);
            if ($reference === '' || mb_strlen($reference) > 120) {
                throw new RefundRefused('Write the bank transfer reference, up to 120 characters.');
            }

            $request->forceFill([
                'alternative_refund_reference' => $reference,
                'alternative_refund_recorded_at' => now(),
            ])->save();

            return $request;
        });
    }
}
