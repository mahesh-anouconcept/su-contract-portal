<?php

namespace App\Invoicing;

/**
 * Splits the GST of an order line across the invoices that bill it, so the pieces always add up to
 * the line's GST and never drift by a cent.
 *
 * A line of $quantity units holds $tax cents of GST (GST is inside the price). The GST that belongs
 * to the first $units units is round-half-up of tax x units / quantity: this is the cumulative figure.
 * An invoice that takes units N to M carries the difference of the cumulative figures. A credit
 * takes it back the same way, so the GST still billed always equals the cumulative figure for the
 * units still billed.
 */
final class Apportion
{
    /** GST inside the first $units units of a line, rounded half up. All values in whole cents or units. */
    public static function gstUpTo(int $tax, int $quantity, int $units): int
    {
        if ($quantity < 1 || $units < 1 || $tax < 1) {
            return 0;
        }

        return intdiv(2 * $tax * min($units, $quantity) + $quantity, 2 * $quantity);
    }

    /** GST for going from $before units billed to $after units billed (negative when units come off). */
    public static function gstBetween(int $tax, int $quantity, int $before, int $after): int
    {
        return self::gstUpTo($tax, $quantity, $after) - self::gstUpTo($tax, $quantity, $before);
    }
}
