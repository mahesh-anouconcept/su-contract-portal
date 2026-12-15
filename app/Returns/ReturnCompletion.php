<?php

namespace App\Returns;

use App\Allowances\Allowances;
use App\Audit\AuditRow;
use App\Emails\OrderEmails;
use App\Enums\Payer;
use App\Lunar\Models\OrderLine;
use App\Models\AllowanceEntry;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Orders\CoveredUnits;
use App\Orders\LinkedDecoration;
use App\Orders\OrderStock;
use App\Orders\OrderSummary;
use App\Orders\PlacedLine;
use App\Orders\PlacedLines;
use App\Orders\RefundCap;
use App\Orders\RefundRequests;
use App\Orders\ReturnCauses;
use App\Shipping\ShippingAlerts;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Finishes a received return: the only place a return moves money or allowance (Task 16B-1). One
 * transaction, in the lock order of the plan: the staff member (`Approve:OrderReturn`), the order row,
 * the return row (its move to completed is the first audited write, so the audit chain head comes next), the allowance accounts in ascending id, then the refund rows. It runs only from
 * `received`, so a repeat or a double click changes nothing (the second is refused), and the
 * refund cause `return:{RMA}:{line}` is unique too. Money is integer cents and goes only through
 * RefundRequests and Allowances. It never locks an invoice and never runs the billing.
 *
 * Per line, for the units staff accepted (received and not wearer-damaged), `returned` goes up by them
 * (the database refuses more than shipped), then:
 * - an employer line: nothing is refunded. A funded line gives each unit back to the allowance
 *   (returnUnit). The next billing run takes the units off the draft or issues an adjustment note.
 * - a card line: card units first (CoveredUnits::cardUnits: what is held, less the covered units still held), are refunded at
 *   the unit price, up to what is left of the shared cap (RefundCap). The rest were covered by the
 *   allowance, so each gives its allowance unit back (returnUnit), with no money.
 * - decoration is credited only for units staff received as faulty: a card-paid decoration line is
 *   refunded its share, an employer-paid one counts the units as returned (so billing credits them).
 *   Freight is never refunded.
 * Accepted units that are not faulty go back to the stock of a tracked variant (OrderStock::restore), last of the locks.
 * If the cap cuts a refund, staff get an alert after the commit.
 */
final class ReturnCompletion
{
    public function __construct(
        private readonly ReturnRequests $requests,
        private readonly PlacedLines $lines,
        private readonly Allowances $allowances,
        private readonly RefundRequests $refunds,
        private readonly ShippingAlerts $alerts,
        private readonly OrderEmails $emails,
        private readonly OrderStock $stock,
    ) {}

    public function complete(int $returnId, Staff $by): OrderReturn
    {
        return $this->requests->inReturn($returnId, $by, ReturnRequests::APPROVE_PERMISSION, function (OrderDetail $locked, OrderReturn $return, Staff $staff): OrderReturn {
            if ($return->status !== OrderReturn::RECEIVED) {
                throw new ReturnRefused('Only a received return can be completed.');
            }

            // The first audited write takes the audit chain head, before any allowance account is locked:
            // the same order OrderExits and Leavers use. The transaction rolls it back if anything below refuses.
            $return->forceFill(['status' => OrderReturn::COMPLETED, 'completed_by_staff_id' => $staff->getKey(), 'completed_at' => now()])->save();

            $parts = $return->lines()->get()->filter(fn (OrderReturnLine $part): bool => (int) $part->accepted_quantity > 0)->values();
            $accountIds = AllowanceEntry::query()->whereIn('order_line_id', $parts->pluck('order_line_id'))
                ->whereIn('type', [AllowanceEntry::RESERVE, AllowanceEntry::COVER])->distinct()->pluck('allowance_account_id')->map(fn (mixed $id): int => (int) $id)->all();

            if ($accountIds !== []) {
                $this->allowances->lockAccounts($accountIds);
            }

            $all = $this->lines->ofOrder($locked->order_id);
            $summary = ['refund_cents' => 0, 'accepted_units' => 0, 'lines' => []];
            $cut = [];
            $resellable = [];

            foreach ($parts as $part) {
                $placed = collect($all)->first(fn (PlacedLine $line): bool => $line->id === $part->order_line_id)
                    ?? throw new ReturnRefused('That item isn’t part of this order.');
                $refunded = $this->returnLine($locked, $return, $part, $placed, $all, $cut);
                $part->forceFill(['refunded_cents' => $refunded])->save();

                // Faulty units are not put back on the shelf: staff count them by hand if they are fixed.
                if ($part->condition !== OrderReturnLine::FAULTY) {
                    $resellable[$part->order_line_id] = ($resellable[$part->order_line_id] ?? 0) + (int) $part->accepted_quantity;
                }
                $summary['refund_cents'] += $refunded;
                $summary['accepted_units'] += (int) $part->accepted_quantity;
                $summary['lines'][] = ['order_line_id' => $part->order_line_id, 'accepted' => $part->accepted_quantity, 'condition' => $part->condition, 'refunded_cents' => $refunded];
            }

            // Last of the locks, after the allowance accounts (see OrderStock).
            $this->stock->restore($locked->order_id, $resellable, "Return {$return->rma} completed");

            AuditRow::write($return, 'return_completed', $staff, [], [
                'staff_id' => $staff->getKey(), 'order_id' => $locked->order_id, 'rma' => $return->rma, ...$summary,
            ], $locked->contract_id);
            $this->emails->returnCompleted($locked, $return, $summary['refund_cents'], $summary['accepted_units']);

            if ($cut !== []) {
                $orderId = $locked->order_id;
                $rma = $return->rma;
                DB::afterCommit(fn () => $this->alerts->raise('A return refund was cut to the refund cap', [
                    "Order #{$orderId}, return {$rma}: ".implode('; ', $cut).'.',
                    'Earlier refunds on the item (staff refunds, other returns or allowance covers) already used part of what shipped. Check the order page.',
                ]));
            }

            return $return;
        });
    }

    /**
     * Applies one return line. Returns the cents refunded to the card for it, decoration included.
     *
     * @param  list<PlacedLine>  $all
     * @param  list<string>  $cut  notes for the alert, added to
     */
    private function returnLine(OrderDetail $locked, OrderReturn $return, OrderReturnLine $part, PlacedLine $placed, array $all, array &$cut): int
    {
        $units = (int) $part->accepted_quantity;
        $line = OrderLine::query()->findOrFail($part->order_line_id);
        $before = $line->returned;

        // The shipped count is read again under the order lock: a return can never go above what shipped.
        if ($before + $units > $line->shipped) {
            throw new ReturnRefused("Only {$line->shipped} of “{$placed->label}” have shipped, so {$units} more cannot be returned.");
        }

        $line->forceFill(['returned' => $before + $units])->save();
        $cardUnits = $line->payer === Payer::Employee->value ? CoveredUnits::cardUnits($line, $units, $before, CoveredUnits::givenBack($line->id)) : 0;
        $allowanceUnits = $line->payer === Payer::Employee->value ? $units - $cardUnits : ($line->allowance_group_id !== null ? $units : 0);

        for ($unit = 0; $unit < $allowanceUnits; $unit++) {
            $this->allowances->returnUnit($line->id);
        }

        $refunded = 0;

        if ($cardUnits > 0) {
            $refunded += $this->refund($locked, $placed, ReturnCauses::for($return->rma, $line->id), $cardUnits * $line->unit_price, RefundCap::left($placed), $cut);
        }

        if ($part->condition === OrderReturnLine::FAULTY) {
            $refunded += $this->creditDecoration($locked, $return, $placed, $units, $all, $cut);
        }

        return $refunded;
    }

    /**
     * Credits the decoration of faulty units. Returns the cents refunded to the card.
     *
     * @param  list<PlacedLine>  $all
     * @param  list<string>  $cut
     */
    private function creditDecoration(OrderDetail $locked, OrderReturn $return, PlacedLine $product, int $units, array $all, array &$cut): int
    {
        $decorations = LinkedDecoration::decorationsOf($product, $all);
        $refunded = 0;

        if ($decorations === [] && collect($all)->contains(fn (PlacedLine $line): bool => $line->type === 'decoration' && $line->productId === $product->productId && $line->membershipId === $product->membershipId && $line->payer === $product->payer)) {
            $orderId = $locked->order_id;
            $rma = $return->rma;
            DB::afterCommit(fn () => $this->alerts->raise('Decoration needs a refund by hand', [
                "Order #{$orderId}, return {$rma}: faulty units came back, but the decoration lines do not link to one product line.",
                'Work out what the decoration of the returned units cost and refund or credit it from the order page.',
            ]));
        }

        foreach ($decorations as $decoration) {
            $row = OrderLine::query()->findOrFail($decoration->id);
            $take = min($units, $row->quantity - $row->returned);

            if ($take < 1) {
                continue;
            }

            if ($decoration->payer === Payer::Employer) {
                $row->forceFill(['returned' => $row->returned + $take])->save();
            } elseif ($locked->card_paid_at !== null) {
                $refunded += $this->refund($locked, $decoration, ReturnCauses::for($return->rma, $decoration->id), $take * $decoration->unitCents, $this->refunds->remainingCents($decoration), $cut);
            }
        }

        return $refunded;
    }

    /**
     * Refunds the smaller of what is wanted and what the cap leaves, and notes a cut. Never asks for 0 cents.
     *
     * @param  list<string>  $cut
     */
    private function refund(OrderDetail $locked, PlacedLine $line, string $cause, int $wanted, int $left, array &$cut): int
    {
        $cents = min($wanted, $left);

        if ($cents < $wanted) {
            $cut[] = "“{$line->label}”: wanted ".OrderSummary::dollars($wanted).', refunded '.OrderSummary::dollars(max(0, $cents));
        }

        if ($cents < 1) {
            return 0;
        }

        $this->refunds->request($locked, $line, $cause, $cents);

        return $cents;
    }
}
