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
        public int $cancelled = 0,
        public bool $overLimit = false,
    ) {}

    /** The units neither shipped nor cancelled yet. */
    public function openUnits(): int
    {
        return max(0, $this->quantity - $this->shipped - $this->cancelled);
    }

    /** What the card paid for the units that did not ship, in cents (the whole line if none shipped). */
    public function unshippedCents(): int
    {
        return self::unshippedValue($this->lineTotalCents, $this->quantity, $this->shipped);
    }

    /** The value of the units of a line that did not ship, rounded to whole cents so nothing is lost or invented. */
    public static function unshippedValue(int $lineTotalCents, int $quantity, int $shipped): int
    {
        if ($shipped <= 0) {
            return $lineTotalCents;
        }

        if ($shipped >= $quantity) {
            return 0;
        }

        $shippedValue = intdiv(2 * $lineTotalCents * $shipped + $quantity, 2 * $quantity);

        return $lineTotalCents - $shippedValue;
    }
}
