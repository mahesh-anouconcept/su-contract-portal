<?php

namespace App\Orders;

use App\Enums\Payer;
use App\Lunar\Models\OrderLine;

/**
 * What returned units took off an order's employer-paid amount (Task 16B): the unit price of each
 * returned unit of an employer-paid line (a product, or a decoration credited by a faulty return).
 * A line's total is always unit price times quantity, so this is exact in whole cents.
 */
final class ReturnedUnits
{
    /**
     * @param  iterable<OrderLine>  $lines  any lines; only employer-paid lines with returned units count
     */
    public static function employerCents(iterable $lines): int
    {
        $cents = 0;

        foreach ($lines as $line) {
            if ($line->payer === Payer::Employer->value && $line->returned > 0) {
                $cents += $line->unit_price * $line->returned;
            }
        }

        return $cents;
    }
}
