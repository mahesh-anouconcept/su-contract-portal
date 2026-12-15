<?php

namespace App\Orders;

use App\Allowances\Allowances;
use App\Allowances\StaffActor;
use App\Audit\AuditChain;
use App\Auth\ClientAccess;
use App\Enums\OrderState;
use App\Enums\Payer;
use App\Lunar\Models\OrderLine;
use App\Models\AllowanceEntry;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Shipping\ShippingAlerts;
use App\Shipping\ShipStationOrders;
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
 * - the rest of a partly shipped order (cancelRest): the unshipped units are released and refunded, a
 *   `cancelled` count is written on each line, and the order ends in `shipped`, not `cancelled`, so it is
 *   still delivered and billed for what shipped.
 * Every exit also gives the unshipped units of tracked variants back to stock (OrderStock::restore), after the accounts.
 * Cancelling or expiring a payment also expires the open Checkout Session (task 14), after commit.
 */
final class OrderExits
{
    public const CANCEL_PERMISSION = 'Cancel:Order';

    /** The refund cause for the units cancelled by cancelRest (one per line: a repeat is refused). */
    public const CANCEL_REST_CAUSE = 'cancel_rest';

    public function __construct(
        private readonly OrderStates $states,
        private readonly PlacedLines $lines,
        private readonly Allowances $allowances,
        private readonly RefundRequests $refunds,
        private readonly CheckoutSessions $sessions,
        private readonly ClientAccess $access,
        private readonly ShipStationOrders $shipStation,
        private readonly ShippingAlerts $alerts,
        private readonly OrderStock $stock,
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
     * Cancels what has not shipped of a partly shipped order: staff with `Cancel:Order`, or the person
     * who placed it. Only product lines count. Each line's open units (not shipped, not cancelled yet)
     * are released from the allowance, refunded if the card paid for them, and written as `cancelled`.
     * The order then moves to shipped. A refund is never more than what is left of the line (earlier
     * refunds count), and a line with nothing left is skipped. Freight is earned and stays. A card-paid
     * decoration line that links to its product line (same item, same person, same quantity) is refunded
     * for the cancelled units; one that does not link is named in a staff alert, so a person refunds it.
     * Adjustment lines are not refunded here. ShipStation is told afterwards, best effort.
     *
     * @param  Staff|Membership  $by  the signed-in person; re-read here
     * @return bool false if the rest was already cancelled
     */
    public function cancelRest(int $orderId, Staff|Membership $by, string $reason): bool
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new OrderRefused('Say why the rest of the order is cancelled (up to 500 characters).');
        }

        $done = DB::transaction(function () use ($orderId, $by, $reason): bool {
            $actor = $by instanceof Staff
                ? OrderActor::staff(StaffActor::assert($by, self::CANCEL_PERMISSION))
                : OrderActor::client($this->lockBuyer($orderId, $by));
            $locked = $this->states->lock($orderId);

            if ($locked->state === OrderState::Shipped && OrderLine::query()->where('order_id', $orderId)->where('cancelled', '>', 0)->exists()) {
                return false;
            }

            if ($locked->state !== OrderState::PartiallyShipped) {
                throw new OrderRefused('Only an order that is partly shipped can have the rest cancelled.');
            }

            $lines = array_values(array_filter($this->lines->ofOrder($orderId), fn (PlacedLine $line): bool => $line->type === 'product' && $line->openUnits() > 0));
            $accountIds = AllowanceEntry::query()->whereIn('order_line_id', array_map(fn (PlacedLine $line): int => $line->id, $lines))
                ->where('type', AllowanceEntry::RESERVE)->distinct()->pluck('allowance_account_id')->map(fn (mixed $id): int => (int) $id)->all();

            // The audit head before the accounts and variants, as the first audited write takes it everywhere else.
            app(AuditChain::class)->lockHead();

            if ($accountIds !== []) {
                $this->allowances->lockAccounts($accountIds);
            }

            $all = $this->lines->ofOrder($orderId);
            $cancelledUnits = [];

            foreach ($lines as $line) {
                if ($line->allowanceGroupId !== null) {
                    $this->allowances->release($line->id, 'Rest of the order cancelled');
                }

                if ($locked->card_paid_at !== null && $line->payer === Payer::Employee) {
                    $this->refundUpToLeft($locked, $line, $line->unshippedCents());
                }

                $cancelledUnits[$line->id] = $line->openUnits();
                OrderLine::query()->findOrFail($line->id)->forceFill(['cancelled' => $line->cancelled + $line->openUnits()])->save();
            }

            // Last of the locks, after the allowance accounts (see OrderStock): the units that will never ship go back on the shelf.
            $this->stock->restore($orderId, $cancelledUnits, "Rest of order #{$orderId} cancelled");

            $unlinked = [];

            foreach ($locked->card_paid_at === null ? [] : $all as $decoration) {
                if ($decoration->type !== 'decoration' || $decoration->payer !== Payer::Employee || $decoration->lineTotalCents < 1) {
                    continue;
                }

                $product = LinkedDecoration::productOf($decoration, $all);

                if ($product === null) {
                    $unlinked[] = $decoration;
                } elseif (($cancelledUnits[$product->id] ?? 0) > 0) {
                    $this->refundUpToLeft($locked, $decoration, PlacedLine::unshippedValue($decoration->lineTotalCents, $decoration->quantity, $decoration->quantity - $cancelledUnits[$product->id]));
                }
            }

            if ($unlinked !== []) {
                $names = implode(', ', array_map(fn (PlacedLine $line): string => "line {$line->id} ({$line->label})", $unlinked));
                DB::afterCommit(fn () => $this->alerts->raise('Decoration needs a refund by hand', [
                    "Order #{$orderId}: the rest was cancelled, but these card-paid decoration lines do not link to one product line: {$names}.",
                    'Work out what the cancelled units cost and refund it from the order page.',
                ]));
            }

            $this->states->apply($locked, OrderState::Shipped, $actor, 'Rest of the order cancelled: '.$reason);

            DB::afterCommit(function () use ($orderId): void {
                try {
                    $this->shipStation->cancelRemaining($orderId);
                } catch (Throwable $failed) {
                    report($failed);
                }
            });

            return true;
        });

        return $done;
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

        // Last of the locks, after the allowance accounts (see OrderStock): every unit that did not ship goes back.
        $this->stock->restore($locked->order_id, collect($lines)->filter(fn (PlacedLine $line): bool => $line->type === 'product')
            ->mapWithKeys(fn (PlacedLine $line): array => [$line->id => $line->openUnits()])->all(), 'Order #'.$locked->order_id.' '.str_replace('_', ' ', $to->value));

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

    /** Refunds the smaller of what is wanted and what is left of the line; a line with nothing left is skipped. */
    private function refundUpToLeft(OrderDetail $locked, PlacedLine $line, int $wanted): void
    {
        $cents = min($wanted, $this->refunds->remainingCents($line));

        if ($cents > 0) {
            $this->refunds->request($locked, $line, self::CANCEL_REST_CAUSE, $cents);
        }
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
        $fresh = $current !== null && $current->is($by) ? Membership::query()->whereKey($by->getKey())->lockForWrite()->first() : null;

        if ($fresh === null || ! $fresh->isActive() || $detail->buyer_membership_id !== $fresh->getKey()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $fresh;
    }
}
