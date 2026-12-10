<?php

namespace App\Allowances;

use Carbon\CarbonImmutable;

/**
 * What the allowance rules need to know about one order line, read while its order row is locked.
 * Order lines arrive with task 13A, which provides the real OrderLines.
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
    ) {}
}
