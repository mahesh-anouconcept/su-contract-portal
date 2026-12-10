<?php

namespace App\Payments;

use App\Enums\RefundStatus;
use App\Models\Contract;
use App\Models\RefundRequest;
use App\Payments\Ports\PayableOrders;
use App\Payments\Ports\PaymentAlerts;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Stripe\Refund;
use Stripe\StripeClient;

/**
 * Sends pending refund requests to Stripe, each exactly once.
 *
 * - The request row is locked for the whole send, so two senders never work on one request.
 * - Before any call, Stripe's own refunds of the payment intent are searched for our request id
 *   (metadata), so a crash after Stripe accepted a refund never refunds a second time, even after
 *   Stripe's 24-hour idempotency memory.
 * - The call carries the request id as the idempotency key.
 * - A request still pending 20 hours after it was made goes to failed, for staff to repay another way.
 */
final class RefundSender
{
    public const GIVE_UP_AFTER_HOURS = 20;

    private const NO_INTENT_REASON = 'The order has no payment intent yet.';

    public const METADATA_KEY = 'refund_request_id';

    public function __construct(
        private StripeClient $stripe,
        private PayableOrders $orders,
        private PaymentAlerts $alerts,
        private ContractContext $context,
    ) {}

    /** Send every pending request in every contract. Returns how many were sent or settled. */
    public function sendAll(): int
    {
        $handled = 0;

        foreach (Contract::query()->orderBy('id')->get() as $contract) {
            $this->context->run($contract, function () use (&$handled): void {
                foreach (RefundRequest::query()->where('status', RefundStatus::Pending->value)->orderBy('id')->pluck('id') as $id) {
                    if ($this->send((int) $id)) {
                        $handled++;
                    }
                }
            });
        }

        return $handled;
    }

    /** Send one request. False when it was not pending (another sender got there first) or Stripe could not be reached. */
    public function send(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $orderId = RefundRequest::query()->whereKey($id)->where('status', RefundStatus::Pending->value)->value('order_id');

            if ($orderId === null) {
                return false;
            }

            // Lock order everywhere: the order first, then its refund request.
            $order = $this->orders->lockForPayment($this->context->id(), (int) $orderId);

            // Re-read under the lock: a stale copy is never trusted.
            $request = RefundRequest::query()->whereKey($id)
                ->where('status', RefundStatus::Pending->value)
                ->lockForUpdate()->first();

            if ($request === null) {
                return false;
            }

            $attempt = ['attempts' => $request->attempts + 1];

            // 12B writes the request without the payment intent: it is read from the order, once, and kept.
            $intentId = $request->payment_intent_id ?? $order?->paymentIntentId;

            if ($intentId === null) {
                if ($this->tooOld($request)) {
                    $this->fail($request, 'The order has no payment intent to refund.');

                    return true;
                }

                // Written once: the same reason every minute would flood the audit trail.
                if ($request->failure_reason !== self::NO_INTENT_REASON) {
                    $request->forceFill(['failure_reason' => self::NO_INTENT_REASON])->save();
                }

                return false;
            }

            $attempt += ['payment_intent_id' => $intentId];

            try {
                // Stripe is asked first, always: after a crash it may already hold this refund, even past 20 hours.
                $refund = $this->findExisting($request, $intentId);

                if ($refund === null) {
                    if ($this->tooOld($request)) {
                        $this->fail($request, 'Not sent within '.self::GIVE_UP_AFTER_HOURS.' hours.');

                        return true;
                    }

                    $refund = $this->create($request, $intentId);
                }
            } catch (RateLimitException $e) {
                // Too many requests: never permanent. Same as any outage.
                return $this->retryLater($request, $attempt, $e);
            } catch (InvalidRequestException $e) {
                // Stripe refused the request itself (for example the charge is fully refunded): a retry cannot help.
                $request->forceFill($attempt)->save();
                $this->fail($request, $this->short($e->getMessage()));

                return true;
            } catch (ApiErrorException $e) {
                return $this->retryLater($request, $attempt, $e);
            }

            if ((int) $refund->amount !== $request->amount_cents) {
                $request->forceFill($attempt)->save();
                $this->fail($request, 'Stripe refund amount differs from the request.');

                return true;
            }

            $status = match ($refund->status) {
                'succeeded' => RefundStatus::Done,
                'failed', 'canceled' => RefundStatus::Failed,
                default => RefundStatus::Sent,
            };

            $request->forceFill($attempt + [
                'status' => $status,
                'stripe_refund_id' => $refund->id,
                'failure_reason' => $status === RefundStatus::Failed ? "Stripe refund {$refund->status}." : null,
            ])->save();

            if ($status === RefundStatus::Failed) {
                $this->alert($request);
            }

            return true;
        });
    }

    /**
     * Network or Stripe trouble: the request stays pending and the next minute tries again.
     *
     * @param  array<string, int|string>  $attempt
     */
    private function retryLater(RefundRequest $request, array $attempt, ApiErrorException $e): bool
    {
        $request->forceFill($attempt + ['failure_reason' => $this->short($e->getMessage())])->save();
        Log::warning('Refund send failed, will retry.', ['refund_request_id' => $request->id]);

        return false;
    }

    private function tooOld(RefundRequest $request): bool
    {
        return $request->created_at->lt(now()->subHours(self::GIVE_UP_AFTER_HOURS));
    }

    private function findExisting(RefundRequest $request, string $intentId): ?Refund
    {
        foreach ($this->stripe->refunds->all(['payment_intent' => $intentId, 'limit' => 100])->autoPagingIterator() as $refund) {
            if (($refund->metadata[self::METADATA_KEY] ?? null) === (string) $request->id) {
                return $refund;
            }
        }

        return null;
    }

    private function create(RefundRequest $request, string $intentId): Refund
    {
        return $this->stripe->refunds->create([
            'payment_intent' => $intentId,
            'amount' => $request->amount_cents,
            'metadata' => [self::METADATA_KEY => (string) $request->id, 'contract_id' => (string) $request->contract_id],
        ], ['idempotency_key' => IdempotencyKey::for("refund-request-{$request->id}")]);
    }

    private function fail(RefundRequest $request, string $reason): void
    {
        $request->forceFill(['status' => RefundStatus::Failed, 'failure_reason' => $reason])->save();
        $this->alert($request);
    }

    private function alert(RefundRequest $request): void
    {
        $this->alerts->raise('refund_failed', [
            'refund_request_id' => $request->id,
            'contract_id' => $request->contract_id,
            'order_id' => $request->order_id,
            'amount_cents' => $request->amount_cents,
            'reason' => $request->failure_reason,
        ]);
    }

    private function short(string $message): string
    {
        return mb_substr($message, 0, 500);
    }
}
