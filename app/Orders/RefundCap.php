<?php

namespace App\Orders;

use App\Enums\RefundStatus;
use App\Models\RefundRequest;

/**
 * The one cap on refunds for goods that shipped: a line's shipped value, less every refund of these
 * three causes that counts: `staff:` (a staff refund), `return:` (a returned unit) and `cover:` (a
 * unit the allowance covered). Refunds for units that never shipped (`cancel_rest`, `exit:`, `edit:`)
 * are not counted, so they never block a return. Pending, sent and done refunds count; a failed one
 * counts only once staff recorded how it was repaid instead.
 */
final class RefundCap
{
    public const CAUSES = [StaffRefunds::CAUSE_PREFIX, ReturnCauses::PREFIX, 'cover:'];

    /** True if a refund with this cause counts against the cap. */
    public static function counts(string $cause): bool
    {
        foreach (self::CAUSES as $prefix) {
            if (str_starts_with($cause, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** What the card has been (or will be) refunded on this line, for the causes that count. */
    public static function counted(int $lineId): int
    {
        return (int) RefundRequest::query()->where('order_line_id', $lineId)
            ->where(function ($causes): void {
                foreach (self::CAUSES as $prefix) {
                    $causes->orWhere('cause', 'like', $prefix.'%');
                }
            })->get()
            ->filter(fn (RefundRequest $refund): bool => $refund->status !== RefundStatus::Failed || $refund->alternative_refund_recorded_at !== null)
            ->sum('amount_cents');
    }

    /** The value of the units of this line that shipped, in cents. */
    public static function shippedValue(PlacedLine $line): int
    {
        return $line->lineTotalCents - $line->unshippedCents();
    }

    /** What can still be refunded for the shipped units of this line, never below 0. */
    public static function left(PlacedLine $line): int
    {
        return max(0, self::shippedValue($line) - self::counted($line->id));
    }
}
