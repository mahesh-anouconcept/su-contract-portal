<?php

namespace App\Orders;

use App\Emails\OrderEmails;
use App\Enums\OrderState;
use App\Enums\Payer;
use Illuminate\Support\Facades\DB;

/**
 * What a card payment does to an order. Task 14 calls received() when Stripe confirms the
 * payment (a verified, de-duplicated webhook, or the hourly sweep finding a paid session).
 *
 * - Waiting for payment: the payment is recorded and approval starts (or the order is approved).
 * - Already on a side exit (cancelled, rejected, expired): the money arrived too late, so a
 *   refund request is written for every card line, in full, once (a repeat changes nothing).
 * - Any other state: a repeated or out-of-order event, which changes nothing.
 */
final class OrderPayments
{
    public const LATE_PAYMENT_CAUSE = 'late_payment';

    public function __construct(
        private readonly OrderStates $states,
        private readonly OrderApprovals $approvals,
        private readonly PlacedLines $lines,
        private readonly RefundRequests $refunds,
        private readonly OrderEmails $emails,
    ) {}

    /** @return bool true if the payment changed anything */
    public function received(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId): bool {
            $locked = $this->states->lock($orderId);

            if ($locked->state === OrderState::Draft) {
                throw new OrderRefused('This order has not been submitted for payment.');
            }

            if ($locked->state === OrderState::AwaitingPayment) {
                $locked->forceFill(['card_paid_at' => now()])->save();
                $this->approvals->start($locked, OrderActor::system('card payment'), 'Paid by card');
                // Only a payment the order accepts gets a receipt. A late payment is refunded in full, and says so in the refund email.
                $this->emails->cardReceipt($locked);

                return true;
            }

            if (! $locked->state->isSideExit() || $locked->card_paid_at !== null) {
                return false;
            }

            $locked->forceFill(['card_paid_at' => now()])->save();

            foreach ($this->lines->ofOrder($locked->order_id) as $line) {
                if ($line->payer === Payer::Employee && $line->lineTotalCents > 0) {
                    $this->refunds->request($locked, $line, self::LATE_PAYMENT_CAUSE, $line->lineTotalCents);
                }
            }

            return true;
        });
    }
}
