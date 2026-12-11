<?php

namespace App\Orders;

use App\Lunar\Models\OrderLine;
use App\Models\AllowanceEntry;

/**
 * The one place that splits a card-paid line into units the allowance covers and units the card paid
 * (Task 16B-1). A staff cover can happen before the units ship, so which units are "covered" is a
 * count, not a position. What is still held is what shipped less what came back; of that, the covered
 * units still held are the covered units less the covered units already given back (the allowance
 * RETURN entries of the line), and the rest were paid by card.
 */
final class CoveredUnits
{
    /** Covered units of this line already given back to the allowance. */
    public static function givenBack(int $orderLineId): int
    {
        return AllowanceEntry::query()->where('order_line_id', $orderLineId)->where('type', AllowanceEntry::RETURN)->count();
    }

    /**
     * Of $units about to come back, how many were paid by card (and so earn a card refund).
     * $returnedBefore is the line's returned count before this return.
     */
    public static function cardUnits(OrderLine $line, int $units, int $returnedBefore, int $givenBack): int
    {
        return max(0, min($units, ($line->shipped - $returnedBefore) - ($line->employer_units - $givenBack)));
    }

    /** Covered units of a card-paid line the employer still owes for: held, shipped and not returned. */
    public static function billable(OrderLine $line, int $givenBack): int
    {
        return max(0, min($line->employer_units - $givenBack, $line->shipped - $line->returned));
    }
}
