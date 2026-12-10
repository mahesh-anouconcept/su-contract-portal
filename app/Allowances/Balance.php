<?php

namespace App\Allowances;

/**
 * One allowance account's figures, all worked out from its entries:
 * - available: the sum of every entry, what the person can still order;
 * - reserved: units on orders not yet dispatched (reserved, not released);
 * - used: units dispatched (or covered) and not returned.
 */
final readonly class Balance
{
    public function __construct(public int $available, public int $reserved, public int $used) {}
}
