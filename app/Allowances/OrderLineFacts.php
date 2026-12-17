<?php

namespace App\Allowances;

use Carbon\CarbonImmutable;

/**
 * What the allowance rules need to know about one order line, read while its order row is locked.
 */
final readonly class OrderLineFacts
{
    public function __construct(
        public int $id,
        public int $orderId,
        public int $membershipId,
        public int $productId,
        public int $quantity,
        public int $shipped,
        public int $returned,
        public bool $employerFunded,
        public bool $paidByCard,
        public ?CarbonImmutable $deliveredOn,
        public int $unitCents = 0,
    ) {}
}
