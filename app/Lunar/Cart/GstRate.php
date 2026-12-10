<?php

namespace App\Lunar\Cart;

use Lunar\Models\ProductVariant;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxZone;

/**
 * The GST percentage Lunar applies to a variant in a tax zone (the zone's rates for the variant's
 * tax class, added up, the way Price::priceIncTax() does), and the rule that an item with no rate
 * is refused unless its tax class is listed as GST-free in config/tax.php.
 */
final class GstRate
{
    public const NOT_TAXED = 'An item in your cart has no GST rate set up, so it can’t be ordered. Ask Southern Uniforms to fix it.';

    /** The percentage (10 for 10%), or 0 when the variant has no rate in the zone. */
    public static function percentage(ProductVariant $variant, ?TaxZone $zone): float
    {
        $zone ??= TaxZone::query()->where('default', true)->first();
        $class = $variant->taxClass;

        if ($zone === null || ! $class instanceof TaxClass) {
            return 0.0;
        }

        return (float) $class->taxRateAmounts()->whereIn('tax_rate_id', $zone->taxRates()->pluck('id'))->sum('percentage');
    }

    public static function isGstFree(ProductVariant $variant): bool
    {
        $class = $variant->taxClass;
        $name = $class instanceof TaxClass ? $class->name : null;

        return $name !== null && in_array(mb_strtolower($name), array_map('mb_strtolower', (array) config('tax.gst_free_tax_classes', [])), true);
    }

    /**
     * The percentage to charge, or a refusal when it is 0 and the class isn't GST-free.
     *
     * @throws CartRefused
     */
    public static function require(ProductVariant $variant, ?TaxZone $zone): float
    {
        $percentage = self::percentage($variant, $zone);

        if ($percentage <= 0 && ! self::isGstFree($variant)) {
            throw new CartRefused(self::NOT_TAXED);
        }

        return $percentage;
    }
}
