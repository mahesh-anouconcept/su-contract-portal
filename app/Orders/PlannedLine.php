<?php

namespace App\Orders;

use App\Enums\Payer;

/**
 * One order line as PayerSplit decided it, ready for checkout (13A) to save. `allowanceGroupId`
 * is set when the line's units come out of an allowance: they are reserved on submit.
 */
final readonly class PlannedLine
{
    public function __construct(
        public int $productId,
        public string $label,
        public int $quantity,
        public Payer $payer,
        public ?int $allowanceGroupId,
        public int $unitCents,
        public int $unitGstCents,
    ) {}

    public function lineTotalCents(): int
    {
        return $this->unitCents * $this->quantity;
    }

    public function gstCents(): int
    {
        return $this->unitGstCents * $this->quantity;
    }
}
