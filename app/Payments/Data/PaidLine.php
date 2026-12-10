<?php

namespace App\Payments\Data;

/** One order line's share of the card payment, in AUD cents. */
final readonly class PaidLine
{
    public function __construct(public int $orderLineId, public int $cardCents) {}
}
