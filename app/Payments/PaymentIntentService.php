<?php

namespace App\Payments;

use App\Auth\ActingOnBehalf;
use App\Enums\OrderPaymentPosition;
use App\Payments\Data\PayableOrder;
use App\Payments\Data\PaymentIntentDetails;
use App\Payments\Ports\PayableOrders;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

/**
 * Creates or reuses the one payment intent of an order. The amount is the order's card total as
 * the server computed it (never a parameter), in AUD cents. Called inside the contract's context.
 */
final class PaymentIntentService
{
    public const CURRENCY = 'aud';

    public function __construct(
        private StripeClient $stripe,
        private PayableOrders $orders,
        private ContractContext $context,
    ) {}

    public function forOrder(int $orderId): PaymentIntentDetails
    {
        ActingOnBehalf::refuseWhileActing('Paying by card');

        return DB::transaction(function () use ($orderId): PaymentIntentDetails {
            $order = $this->orders->lockForPayment($this->context->id(), $orderId)
                ?? throw new LogicException("Order [{$orderId}] is not in this contract.");

            if ($order->position !== OrderPaymentPosition::AwaitingPayment) {
                throw new LogicException("Order [{$orderId}] is not awaiting payment.");
            }

            if ($order->cardTotalCents < 1) {
                throw new LogicException("Order [{$orderId}] has no card total to charge.");
            }

            $intent = $order->paymentIntentId !== null
                ? $this->reuse($order, $order->paymentIntentId)
                : $this->create($order);

            return new PaymentIntentDetails($intent->id, (string) $intent->client_secret, (int) $intent->amount, (string) $intent->status);
        });
    }

    private function create(PayableOrder $order): PaymentIntent
    {
        // The amount is in the key, so a changed total after a crash is a new intent rather than a
        // Stripe "same key, different request" error. The key never repeats for the same request.
        $intent = $this->stripe->paymentIntents->create([
            'amount' => $order->cardTotalCents,
            'currency' => self::CURRENCY,
            'payment_method_types' => ['card'],
            'metadata' => ['order_id' => (string) $order->id, 'contract_id' => (string) $order->contractId],
        ], ['idempotency_key' => IdempotencyKey::for("order-{$order->contractId}-{$order->id}-intent-{$order->cardTotalCents}")]);

        $this->orders->recordPaymentIntent($order, $intent->id);

        return $intent;
    }

    private function reuse(PayableOrder $order, string $intentId): PaymentIntent
    {
        $intent = $this->stripe->paymentIntents->retrieve($intentId);

        if (in_array($intent->status, ['succeeded', 'processing'], true)) {
            throw new PaymentAlreadyMade("The payment intent of order [{$order->id}] is {$intent->status}.");
        }

        if ($intent->status === 'canceled') {
            throw new LogicException("The payment intent of order [{$order->id}] is canceled and cannot be reused.");
        }

        if ((int) $intent->amount !== $order->cardTotalCents) {
            return $this->stripe->paymentIntents->update($intentId, ['amount' => $order->cardTotalCents]);
        }

        return $intent;
    }
}
