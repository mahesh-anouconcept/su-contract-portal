<?php

namespace App\Orders;

use App\Enums\Payer;
use App\Lunar\Models\OrderLine;

/**
 * The one place that works out what cancelRest took off an order's employer-paid amount.
 *
 * `employer_total_cents` is the sum of the totals of the employer-paid lines, fixed when the order is
 * placed. A line's total is always unit price times quantity (a database CHECK), so the value of its
 * cancelled units is exactly unit price times cancelled units, in whole cents.
 */
final class CancelledUnits
{
    /**
     * @param  iterable<OrderLine>  $lines  any lines; only employer-paid lines with cancelled units count
     */
    public static function employerCents(iterable $lines): int
    {
        $cents = 0;

        foreach ($lines as $line) {
            if ($line->payer === Payer::Employer->value && $line->cancelled > 0) {
                $cents += $line->unit_price * $line->cancelled;
            }
        }

        return $cents;
    }

    /**
     * The employer-paid amount net of cancelled units.
     *
     * @param  iterable<OrderLine>  $lines
     */
    public static function netEmployerCents(int $employerTotalCents, iterable $lines): int
    {
        return max(0, $employerTotalCents - self::employerCents($lines));
    }
}
