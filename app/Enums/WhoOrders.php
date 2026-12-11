<?php

namespace App\Enums;

/** The contract's who-can-order answer (the `who_can_order` block). */
enum WhoOrders: string
{
    case People = 'people';
    case Others = 'others';
    case Both = 'both';
}
