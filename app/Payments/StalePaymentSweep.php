<?php

namespace App\Payments;

use App\Enums\OrderPaymentPosition;
use App\Models\Contract;
use App\Payments\Data\OrderRef;
use App\Payments\Ports\PayableOrders;
use App\Payments\Ports\PaymentAlerts;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

/**
 * Every minute: orders awaiting payment for more than 60 minutes are checked with Stripe. A paid
 * one is confirmed (a missed webhook), an unpaid one has its intent cancelled and the order
 * expires. Stripe's "processing" counts as not expired yet. Covers missed webhooks; a late
 * webhook then finds the order already moved on.
 */
final class StalePaymentSweep
{
    public const EXPIRE_AFTER_MINUTES = 60;

    public function __construct(
        private StripeClient $stripe,
        private PayableOrders $orders,
        private PaymentConfirmer $confirmer,
        private PaymentAlerts $alerts,
        private ContractContext $context,
    ) {}

    /** @return int how many orders were confirmed or expired */
    public function run(): int
    {
        $handled = 0;
        $cutoff = now()->subMinutes(self::EXPIRE_AFTER_MINUTES)->toImmutable();

        foreach ($this->orders->staleAwaitingPayment($cutoff) as $ref) {
            try {
                $handled += $this->sweepOne($ref, $cutoff) ? 1 : 0;
            } catch (InvalidRequestException $e) {
                if ($e->getStripeCode() !== 'resource_missing') {
                    $this->reportStripeError($ref, $e);

                    continue;
                }

                // Stripe does not know this payment number (deleted, or from another Stripe account). Retrying cannot help,
                // so skip the order, say so once a day (log and staff alert), and carry on with the others.
                if (Cache::add("sweep-unknown-intent:{$ref->orderId}", true, now()->addDay())) {
                    $this->alerts->raise('sweep_unknown_payment_intent', [
                        'order_id' => $ref->orderId,
                        'contract_id' => $ref->contractId,
                        'message' => "Stripe can't find the payment for order {$ref->orderId}. Check the Stripe keys and mode (test or live).",
                    ]);
                    Log::warning('Stale payment sweep: Stripe does not know this order\'s payment number; skipped.', ['order_id' => $ref->orderId]);
                }
            } catch (ApiErrorException $e) {
                // One order's Stripe trouble must not stop the rest; the next minute tries it again.
                $this->reportStripeError($ref, $e);
            }
        }

        return $handled;
    }

    private function reportStripeError(OrderRef $ref, ApiErrorException $e): void
    {
        Log::error('Stale payment sweep: Stripe error.', ['order_id' => $ref->orderId, 'error' => $e->getMessage()]);
        $this->alerts->raise('sweep_stripe_error', ['order_id' => $ref->orderId, 'contract_id' => $ref->contractId]);
    }

    private function sweepOne(OrderRef $ref, \DateTimeInterface $cutoff): bool
    {
        $contract = Contract::query()->find($ref->contractId);

        if ($contract === null) {
            return false;
        }

        return $this->context->run($contract, fn (): bool => DB::transaction(function () use ($ref, $cutoff): bool {
            $order = $this->orders->lockForPayment($ref->contractId, $ref->orderId);

            // Re-checked under the lock: a webhook or a person may have moved it since the list was read.
            if ($order === null
                || $order->position !== OrderPaymentPosition::AwaitingPayment
                || $order->awaitingPaymentSince === null
                || $order->awaitingPaymentSince->gt($cutoff)) {
                return false;
            }

            if ($order->paymentIntentId === null) {
                $this->orders->expire($order);

                return true;
            }

            $intent = $this->stripe->paymentIntents->retrieve($order->paymentIntentId);

            if ($intent->status === 'processing') {
                return false;
            }

            if (! in_array($intent->status, ['succeeded', 'canceled'], true)) {
                $this->stripe->paymentIntents->cancel($intent->id, null, ['idempotency_key' => IdempotencyKey::for("sweep-cancel-{$intent->id}")]);
                // The real status is read again: the person may have paid while we were cancelling.
                $intent = $this->stripe->paymentIntents->retrieve($intent->id);
            }

            return $this->settle($ref->orderId, $intent);
        }));
    }

    private function settle(int $orderId, PaymentIntent $intent): bool
    {
        if ($intent->status === 'succeeded') {
            $this->confirmer->confirm($orderId, $intent->id, (int) $intent->amount_received, (string) $intent->currency);

            return true;
        }

        if ($intent->status === 'canceled') {
            $order = $this->orders->lockForPayment($this->context->id(), $orderId);
            if ($order !== null && $order->position === OrderPaymentPosition::AwaitingPayment) {
                $this->orders->expire($order);
            }

            return true;
        }

        // Still open after a cancel attempt (or "processing" began meanwhile): leave it for the next run.
        return false;
    }
}
