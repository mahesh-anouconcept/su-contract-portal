<?php

namespace App\Payments;

use App\Emails\OrderEmails;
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
    public function __construct(private PaymentAlerts $alerts, private OrderEmails $emails) {}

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

            if (($request->payment_intent_id !== null && $request->payment_intent_id !== ($refund['payment_intent'] ?? null)) || $request->amount_cents !== (int) ($refund['amount'] ?? 0)) {
                $this->alerts->raise('refund_mismatch', ['refund_request_id' => $request->id, 'stripe_refund_id' => $refundId]);

                return 'refused:refund_mismatch';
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

            // Allowed: pending or sent to done or failed, and done to failed (Stripe can fail a refund
            // after it reported success). Failed never returns to done: money and records disagree, a person decides.
            if ($request->status === RefundStatus::Failed && $target === RefundStatus::Done) {
                $this->alerts->raise('refund_conflict', [
                    'refund_request_id' => $request->id,
                    'contract_id' => $request->contract_id,
                    'order_id' => $request->order_id,
                    'stripe_refund_id' => $refundId,
                ]);

                return 'refused:refund_conflict';
            }

            if ($request->status === $target) {
                return 'ignored:already_settled';
            }

            $request->forceFill([
                'status' => $target,
                'stripe_refund_id' => $request->stripe_refund_id ?? $refundId,
                'failure_reason' => $target === RefundStatus::Failed ? "Stripe refund {$stripeStatus}." : null,
            ])->save();

            if ($target === RefundStatus::Done) {
                // Only on the move to done: a repeat event is "already settled" above and sends nothing.
                $this->emails->refund($request);
            }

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
