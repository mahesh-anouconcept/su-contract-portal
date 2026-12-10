<?php

namespace App\Orders;

use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Auth\StaffRoles;
use App\Enums\RefundStatus;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * A staff member refunds a card-paid item, or records how a failed refund was repaid instead
 * (Task 11A). The money rules stay in RefundRequests; this class adds who may ask and the staff caps.
 *
 * One transaction, in the lock order of 12B: (1) the staff actor, re-read, active with MFA, holding
 * `Refund:Order` and allowed to see the order's contract (StaffActor::assert, inside the order's
 * contract), (2) the order row (OrderStates::lock), (3) the refund request. The audit row names the
 * staff member, the reason, the item and the cents, and is written in the same transaction.
 *
 * - A reason is required (3 to 500 characters).
 * - Only a card-paid item, and only up to the value of the units that shipped, less what staff
 *   already refunded on it. Refunding unshipped goods would block a later cancel, which refunds them.
 * - The cause is `staff:<token>:<line id>`, the token being one the server made when the form opened. A retry with the same
 *   token is refused by the database's unique (order_line_id, cause), so a double click pays once.
 */
final class StaffRefunds
{
    public const PERMISSION = 'Refund:Order';

    public const CAUSE_PREFIX = 'staff:';

    public function __construct(
        private readonly StaffOrderReader $reader,
        private readonly OrderStates $states,
        private readonly PlacedLines $lines,
        private readonly RefundRequests $refunds,
        private readonly ContractContext $context,
    ) {}

    /** A new token for one refund form. The page keeps it in a locked property. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function refund(int $orderId, int $lineId, int $cents, string $reason, string $token, Staff $by): RefundRequest
    {
        $reason = self::reason($reason);

        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new OrderRefused('Open the refund form again and retry.');
        }

        return $this->inOrder($orderId, $by, function (OrderDetail $order, Staff $staff) use ($lineId, $cents, $reason, $token): RefundRequest {
            $locked = $this->states->lock($order->order_id);
            $line = collect($this->lines->ofOrder($locked->order_id))->first(fn (PlacedLine $saved): bool => $saved->id === $lineId)
                ?? throw new OrderRefused('That item isn’t part of this order.');

            $shipped = $line->lineTotalCents - $line->unshippedCents();
            $already = $this->counted($line->id, self::CAUSE_PREFIX.'%');

            if ($shipped < 1) {
                throw new OrderRefused('Nothing on this item has shipped, so there is nothing to refund yet. Cancel the order instead.');
            }

            if ($already + $cents > $shipped) {
                throw new OrderRefused('A refund can only cover items that have shipped: at most '.OrderSummary::dollars(max(0, $shipped - $already)).' more for this item.');
            }

            // The token belongs to one line: a replayed token never refunds a different line.
            if (RefundRequest::query()->where('order_id', $locked->order_id)->where('cause', 'like', self::CAUSE_PREFIX.$token.':%')->exists()) {
                throw new OrderRefused('This refund has already been requested.');
            }

            $refund = $this->refunds->request($locked, $line, self::CAUSE_PREFIX.$token.':'.$line->id, $cents);
            AuditRow::write($refund, 'staff_refund', $staff, [], [
                'staff_id' => $staff->getKey(), 'order_id' => $locked->order_id, 'order_line_id' => $line->id, 'amount_cents' => $cents, 'reason' => $reason,
            ], $locked->contract_id);

            return $refund;
        });
    }

    /** Records the bank transfer reference for a failed refund of this order. Same checks as refund(). */
    public function recordAlternative(int $orderId, int $refundRequestId, string $reference, Staff $by): RefundRequest
    {
        return $this->inOrder($orderId, $by, function (OrderDetail $order, Staff $staff) use ($refundRequestId, $reference): RefundRequest {
            $locked = $this->states->lock($order->order_id);
            $failed = RefundRequest::query()->whereKey($refundRequestId)->where('order_id', $locked->order_id)->first()
                ?? throw (new ModelNotFoundException)->setModel(RefundRequest::class, [$refundRequestId]);

            // A staff refund repaid another way counts again, so it must still fit the shipped cap
            // (a failed refund may already have been re-issued).
            if (str_starts_with((string) $failed->cause, self::CAUSE_PREFIX) && $failed->alternative_refund_recorded_at === null) {
                $line = collect($this->lines->ofOrder($locked->order_id))->first(fn (PlacedLine $saved): bool => $saved->id === (int) $failed->order_line_id)
                    ?? throw new OrderRefused('That item isn’t part of this order.');
                $shipped = $line->lineTotalCents - $line->unshippedCents();

                if ($this->counted($line->id, self::CAUSE_PREFIX.'%') + (int) $failed->amount_cents > $shipped) {
                    throw new OrderRefused('This item has already been refunded up to its shipped value, so this repayment cannot be recorded.');
                }
            }

            $request = $this->refunds->recordAlternativeRefund($refundRequestId, $reference);
            AuditRow::write($request, 'staff_alternative_refund', $staff, [], [
                'staff_id' => $staff->getKey(), 'order_id' => $order->order_id, 'amount_cents' => $request->amount_cents, 'reference' => $request->alternative_refund_reference,
            ], $order->contract_id);

            return $request;
        });
    }

    /**
     * Reads the order through the staff reader (a hidden or missing order is "not found"), then runs
     * $work in one transaction inside the order's contract, after the actor is re-read there.
     *
     * @template T
     *
     * @param  \Closure(OrderDetail, Staff): T  $work
     * @return T
     */
    private function inOrder(int $orderId, Staff $by, \Closure $work): mixed
    {
        $signedIn = Auth::guard(StaffRoles::GUARD)->user();
        $fresh = $signedIn instanceof Staff && $by->is($signedIn) ? Staff::query()->find($by->getKey()) : null;
        $order = $fresh === null ? null : $this->reader->order($orderId, $fresh);

        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(OrderDetail::class, [$orderId]);
        }

        return DB::transaction(fn () => $this->context->run($order->contract, function () use ($by, $order, $work): mixed {
            $staff = StaffActor::assert($by, self::PERMISSION);

            return $work($order, $staff);
        }));
    }

    /** What the card has been (or will be) refunded on this line by causes like $cause: pending, sent, done, or repaid another way. */
    private function counted(int $lineId, string $cause): int
    {
        return (int) RefundRequest::query()->where('order_line_id', $lineId)->where('cause', 'like', $cause)->get()
            ->filter(fn (RefundRequest $refund): bool => $refund->status !== RefundStatus::Failed || $refund->alternative_refund_recorded_at !== null)
            ->sum('amount_cents');
    }

    private static function reason(string $reason): string
    {
        $reason = trim(preg_replace('/\p{Cc}/u', ' ', $reason) ?? '');

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new OrderRefused('Say why the refund is made (3 to 500 characters).');
        }

        return $reason;
    }
}
