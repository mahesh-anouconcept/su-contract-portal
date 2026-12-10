<?php

namespace App\Payments;

use App\Payments\Data\PayableOrder;
use App\Payments\Ports\PayableOrders;
use Carbon\CarbonImmutable;

/**
 * Placeholder until 13A binds the real orders. Every call is refused, so a webhook gets a 5xx
 * (Stripe retries) and nothing is half-processed.
 */
final class UnwiredPayableOrders implements PayableOrders
{
    public function lockForPayment(int $contractId, int $orderId): ?PayableOrder
    {
        throw $this->refuse();
    }

    public function recordPaymentIntent(PayableOrder $order, string $intentId): void
    {
        throw $this->refuse();
    }

    public function markPaid(PayableOrder $order, string $intentId, int $amountCents): void
    {
        throw $this->refuse();
    }

    public function expire(PayableOrder $order): void
    {
        throw $this->refuse();
    }

    public function cardLines(PayableOrder $order): array
    {
        throw $this->refuse();
    }

    public function cardCentsForLine(PayableOrder $order, int $lineId): ?int
    {
        throw $this->refuse();
    }

    public function staleAwaitingPayment(CarbonImmutable $cutoff): array
    {
        throw $this->refuse();
    }

    private function refuse(): PaymentsNotWired
    {
        return new PaymentsNotWired('Orders are not connected to payments yet (Task 13A).');
    }
}
