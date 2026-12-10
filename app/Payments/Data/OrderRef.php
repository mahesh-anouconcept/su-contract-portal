<?php

namespace App\Payments\Data;

final readonly class OrderRef
{
    public function __construct(public int $contractId, public int $orderId) {}
}
