<?php

namespace App\Allowances;

use LogicException;

/**
 * Until task 13A builds order lines, no order line exists: reserve, release, return and cover
 * find nothing and refuse, and every balance has nothing shipped.
 */
final class NoOrderLines implements OrderLines
{
    public function lockForLine(int $lineId): ?OrderLineFacts
    {
        return null;
    }

    public function shipped(array $lineIds): array
    {
        return [];
    }

    public function coverUnits(OrderLineFacts $line, array $coverEntryIds): void
    {
        throw new LogicException('Order lines arrive with task 13A.');
    }
}
