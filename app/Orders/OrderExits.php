<?php

namespace App\Orders;

use App\Allowances\Allowances;
use App\Allowances\StaffActor;
use App\Auth\ClientAccess;
use App\Enums\OrderState;
use App\Enums\Payer;
use App\Models\AllowanceEntry;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * The side exits: an order that ends without shipping in full (plan, "On any side exit").
 *
 * Each exit is one transaction under the lock order (actor, order row, allowance accounts in
 * ascending id): the state change, the release of every reservation that hasn't shipped, and the
 * refund requests for what the card paid for unshipped lines, saved with it. A crash can't lose a
 * refund and a repeat can't double it: an order already in the exit's state changes nothing.
 *
 * - rejected, approval_expired, cancelled: release, and refund the card lines (if they were paid).
 * - payment_expired: nothing was paid, so only the release.
 * - cancelled after part shipped: only the unshipped units are released and refunded.
 * Cancelling or expiring a payment also expires the open Checkout Session (task 14), after commit.
 */
final class OrderExits
{
    public const CANCEL_PERMISSION = 'Cancel:Order';

    public function __construct(
        private readonly OrderStates $states,
        private readonly PlacedLines $lines,
        private readonly Allowances $allowances,
        private readonly RefundRequests $refunds,
        private readonly CheckoutSessions $sessions,
        private readonly ClientAccess $access,
    ) {}

    /**
     * Cancels an order: staff with `Cancel:Order`, or the person who placed it (signed in).
     *
     * @param  Staff|Membership  $by  the signed-in person; re-read here
     * @return bool false if the order was already cancelled
     */
    public function cancel(int $orderId, Staff|Membership $by, string $reason): bool
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new OrderRefused('Say why the order is cancelled (up to 500 characters).');
        }

        return DB::transaction(function () use ($orderId, $by, $reason): bool {
            $actor = $by instanceof Staff
                ? OrderActor::staff(StaffActor::assert($by, self::CANCEL_PERMISSION))
                : OrderActor::client($this->lockBuyer($orderId, $by));
            $locked = $this->states->lock($orderId);

            return $this->leave($locked, OrderState::Cancelled, $actor, $reason);
        });
    }

    /**
     * Expires an order whose approval step ran out of time (the hourly job). Does nothing if the
     * order moved on, or no step is overdue.
     */
    public function expireApproval(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId): bool {
            $locked = $this->states->lock($orderId);

            if ($locked->state !== OrderState::AwaitingApproval || ! $this->hasOverdueStep($locked)) {
                return false;
            }

            return $this->leave($locked, OrderState::ApprovalExpired, OrderActor::system('approval expiry'), 'Nobody approved the order in time');
        });
    }

    /** Expires an order whose payment was never made (Stripe's expiry event, or the hourly sweep). */
    public function expirePayment(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId): bool {
            $locked = $this->states->lock($orderId);

            return $this->leave($locked, OrderState::PaymentExpired, OrderActor::system('payment expiry'), 'The payment was not made in time');
        });
    }

    /**
     * Takes a locked order out through a side exit. Callers hold the order lock inside a
     * transaction. Returns false, changing nothing, if the order is already in that state.
     */
    public function leave(OrderDetail $locked, OrderState $to, OrderActor $actor, string $reason): bool
    {
        if (! $to->isSideExit()) {
            throw new OrderRefused('That is not a way for an order to end.');
        }

        if ($locked->state === $to) {
            return false;
        }

        $this->states->apply($locked, $to, $actor, $reason);

        // Steps still open when the order ends are closed, so no inbox or job ever sees them again.
        foreach (OrderApproval::query()->where('order_id', $locked->order_id)->where('decision', OrderApproval::PENDING)->orderBy('id')->get() as $open) {
            $open->forceFill(['decision' => OrderApproval::CLOSED, 'decided_at' => now()])->save();
        }

        $lines = $this->lines->ofOrder($locked->order_id);
        $accountIds = AllowanceEntry::query()->whereIn('order_line_id', array_map(fn (PlacedLine $line): int => $line->id, $lines))
            ->where('type', AllowanceEntry::RESERVE)->distinct()->pluck('allowance_account_id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($accountIds !== []) {
            $this->allowances->lockAccounts($accountIds);
        }

        foreach ($lines as $line) {
            if ($line->allowanceGroupId !== null) {
                $this->allowances->release($line->id, 'Order '.str_replace('_', ' ', $to->value));
            }
        }

        if ($locked->card_paid_at !== null) {
            foreach ($lines as $line) {
                $cents = $line->unshippedCents();

                if ($line->payer === Payer::Employee && $cents > 0) {
                    $this->refunds->request($locked, $line, 'exit:'.$to->value, $cents);
                }
            }
        }

        if (in_array($to, [OrderState::Cancelled, OrderState::PaymentExpired], true)) {
            $orderId = $locked->order_id;
            DB::afterCommit(function () use ($orderId): void {
                try {
                    $this->sessions->expire($orderId);
                } catch (Throwable $failed) {
                    // The state is already saved. A payment that still arrives is refunded (OrderPayments).
                    report($failed);
                }
            });
        }

        return true;
    }

    private function hasOverdueStep(OrderDetail $locked): bool
    {
        return OrderApproval::query()->where('order_id', $locked->order_id)->where('decision', OrderApproval::PENDING)
            ->where('expires_at', '<=', now())->exists();
    }

    /** The signed-in person, locked, who must also be the order's buyer. */
    private function lockBuyer(int $orderId, Membership $by): Membership
    {
        $current = $this->access->current();
        $detail = OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
        $fresh = $current !== null && $current->is($by) ? Membership::query()->whereKey($by->getKey())->lockForUpdate()->first() : null;

        if ($fresh === null || ! $fresh->isActive() || $detail->buyer_membership_id !== $fresh->getKey()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $fresh;
    }
}
