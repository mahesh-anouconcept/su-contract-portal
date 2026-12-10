<?php

namespace App\Orders;

/** The refund cause of a returned unit: `return:{RMA}:{line id}`. One per return and line, so a repeat is refused. */
final class ReturnCauses
{
    public const PREFIX = 'return:';

    public static function for(string $rma, int $lineId): string
    {
        return self::PREFIX.$rma.':'.$lineId;
    }
}
