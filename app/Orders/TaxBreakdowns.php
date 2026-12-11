<?php

namespace App\Orders;

/**
 * Builds the tax_breakdown JSON of an order or an order line in the shape Lunar's TaxBreakdown cast
 * reads: description, identifier, percentage, value (integer cents) and currency_code. Lunar's
 * activity-log hook runs that cast on every update of a line, so a wrong shape crashes shipping,
 * cancelling and refunds. OrderWriter and the test stubs both build it here, so they cannot drift.
 */
final class TaxBreakdowns
{
    public const CURRENCY = 'AUD';

    /**
     * GST per rate. A part without a rate falls back to its GST share of the price.
     *
     * @param  list<array{total_cents: int, gst_cents: int, percent?: float|null}>  $parts  total_cents is GST included
     * @return list<array{description: string, identifier: string, percentage: float, value: int, currency_code: string}>
     */
    public static function gst(array $parts): array
    {
        $byRate = [];

        foreach ($parts as $part) {
            $net = $part['total_cents'] - $part['gst_cents'];
            $rate = $part['percent'] ?? ($net > 0 ? round($part['gst_cents'] / $net * 100, 2) : 0.0);
            $byRate[(string) $rate] = ($byRate[(string) $rate] ?? 0) + $part['gst_cents'];
        }

        $breakdown = [];

        foreach ($byRate as $rate => $cents) {
            $breakdown[] = ['description' => 'GST', 'identifier' => 'gst', 'percentage' => (float) $rate, 'value' => $cents, 'currency_code' => self::CURRENCY];
        }

        return $breakdown;
    }
}
