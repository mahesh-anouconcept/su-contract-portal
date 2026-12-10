<?php

namespace App\Payments;

use App\Enums\RefundStatus;
use App\Models\RefundRequest;
use App\Payments\Ports\PaymentAlerts;
use Illuminate\Support\Facades\DB;

/**
 * Applies what Stripe says about a refund to our request. Matching is on the refund's own
 * refund_request_id metadata. Allowed moves: pending or sent to done or failed. A request that
 * is already done or failed never changes again. Runs inside the contract's context.
 */
final class RefundReconciler
{
    public function __construct(private PaymentAlerts $alerts) {}

    /**
     * @param  array<string, mixed>  $refund  the Stripe refund, as an array
     * @return string the outcome, for the event ledger
     */
    public function apply(array $refund): string
    {
        return DB::transaction(function () use ($refund): string {
            $requestId = $refund['metadata'][RefundSender::METADATA_KEY] ?? null;
            $refundId = (string) ($refund['id'] ?? '');

            if (! is_string($requestId) || ! ctype_digit($requestId)) {
                $this->alerts->raise('refund_without_request', ['stripe_refund_id' => $refundId, 'amount_cents' => (int) ($refund['amount'] ?? 0)]);

                return 'ignored:no_request_id';
            }

            $request = RefundRequest::query()->whereKey((int) $requestId)->lockForUpdate()->first();

            if ($request === null) {
                return 'ignored:unknown_request';
            }

            if ($request->payment_intent_id !== ($refund['payment_intent'] ?? null) || $request->amount_cents !== (int) ($refund['amount'] ?? 0)) {
                $this->alerts->raise('refund_mismatch', ['refund_request_id' => $request->id, 'stripe_refund_id' => $refundId]);

                return 'refused:refund_mismatch';
            }

            if (! in_array($request->status, [RefundStatus::Pending, RefundStatus::Sent], true)) {
                return 'ignored:already_settled';
            }

            $stripeStatus = (string) ($refund['status'] ?? '');
            $target = match ($stripeStatus) {
                'succeeded' => RefundStatus::Done,
                'failed', 'canceled' => RefundStatus::Failed,
                default => null,
            };

            if ($target === null) {
                return 'ignored:refund_not_settled';
            }

            $request->forceFill([
                'status' => $target,
                'stripe_refund_id' => $request->stripe_refund_id ?? $refundId,
                'failure_reason' => $target === RefundStatus::Failed ? "Stripe refund {$stripeStatus}." : null,
            ])->save();

            if ($target === RefundStatus::Failed) {
                $this->alerts->raise('refund_failed', [
                    'refund_request_id' => $request->id,
                    'contract_id' => $request->contract_id,
                    'order_id' => $request->order_id,
                    'amount_cents' => $request->amount_cents,
                    'reason' => $request->failure_reason,
                ]);
            }

            return 'processed:refund_'.$target->value;
        });
    }
}
