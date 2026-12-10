<?php

namespace App\Enums;

/** Who must approve an order before it ships (a contract setting, resolved per person). */
enum ApprovalMode: string
{
    case None = 'none';
    case Su = 'su';
    case ClientAdmin = 'client_admin';
    case Both = 'both';
    case OverAllocationOnly = 'over_allocation_only';

    /** Used to break a tie between equally specific rules: the stricter mode wins. */
    public function strictness(): int
    {
        return match ($this) {
            self::None => 0,
            self::OverAllocationOnly => 1,
            self::ClientAdmin => 2,
            self::Su => 3,
            self::Both => 4,
        };
    }
}
