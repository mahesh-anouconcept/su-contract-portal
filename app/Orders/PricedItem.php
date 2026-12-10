<?php

namespace App\Orders;

/**
 * One thing being ordered, priced by the server (6A's guarded unit price from the cart, never a
 * value from the browser). Integer cents, GST included, and the GST inside each unit. The variant
 * is what checkout saves on the order line.
 */
final readonly class PricedItem
{
    public function __construct(
        public int $productId,
        public string $label,
        public int $quantity,
        public int $unitCents,
        public int $unitGstCents,
        public ?int $variantId = null,
        public ?float $taxPercent = null,
    ) {}
}
