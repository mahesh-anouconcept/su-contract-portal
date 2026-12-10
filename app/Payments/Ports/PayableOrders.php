<?php

namespace App\Payments\Ports;

use App\Payments\Data\OrderRef;
use App\Payments\Data\PaidLine;
use App\Payments\Data\PayableOrder;
use Carbon\CarbonImmutable;

/**
 * What the payment code needs from orders. The order module (13A, with 12B's states) implements
 * it; Task 14 tests use a stub. Every method except staleAwaitingPayment() runs inside the
 * current contract's context and inside the caller's database transaction.
 */
interface PayableOrders
{
    /**
     * Lock the order row (12A's lock order) and describe it. Null when no such order exists in
     * the contract.
     */
    public function lockForPayment(int $contractId, int $orderId): ?PayableOrder;

    /** Save the payment intent's id on the order. */
    public function recordPaymentIntent(PayableOrder $order, string $intentId): void;

    /**
     * Record the Lunar transaction and move the order out of awaiting_payment to awaiting_approval
     * or approved (12B), with its audit row. Only called while the order is awaiting payment.
     */
    public function markPaid(PayableOrder $order, string $intentId, int $amountCents): void;

    /** Move an unpaid order to payment_expired and release its reservations (12A). */
    public function expire(PayableOrder $order): void;

    /**
     * The card-paid lines of the order and each line's card share.
     *
     * @return list<PaidLine>
     */
    public function cardLines(PayableOrder $order): array;

    /** The card amount of one line of this order in cents, or null if the line is not on this order. */
    public function cardCentsForLine(PayableOrder $order, int $lineId): ?int;

    /**
     * Orders in awaiting_payment since before the cutoff, across every contract. Read only: the
     * sweep locks and re-checks each one.
     *
     * @return list<OrderRef>
     */
    public function staleAwaitingPayment(CarbonImmutable $cutoff): array;
}
