<?php

namespace App\Orders;

use App\Enums\Payer;

/**
 * One saved order line, as 12B needs it, read while the order is locked. Money is integer cents,
 * GST included. `allowanceGroupId` is set only when the line's units are reserved against an
 * allowance (its payer is then the employer); employer lines with no group are paid by the
 * employer outright.
 */
final readonly class PlacedLine
{
    public function __construct(
        public int $id,
        public int $membershipId,
        public int $productId,
        public string $label,
        public int $quantity,
        public int $shipped,
        public Payer $payer,
        public ?int $allowanceGroupId,
        public int $unitCents,
        public int $lineTotalCents,
        public int $gstCents,
        public string $type = 'product',
    ) {}

    /** What the card paid for the units that did not ship, in cents (the whole line if none shipped). */
    public function unshippedCents(): int
    {
        if ($this->shipped <= 0) {
            return $this->lineTotalCents;
        }

        if ($this->shipped >= $this->quantity) {
            return 0;
        }

        $shippedValue = intdiv(2 * $this->lineTotalCents * $this->shipped + $this->quantity, 2 * $this->quantity);

        return $this->lineTotalCents - $shippedValue;
    }
}
