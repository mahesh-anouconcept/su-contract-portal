<?php

namespace App\Enums;

/** Who must approve an order before it ships (a contract setting). */
enum ApprovalMode: string
{
    case None = 'none';
    case Su = 'su';
    case ClientAdmin = 'client_admin';
    case Both = 'both';
    case OverAllocationOnly = 'over_allocation_only';
}
