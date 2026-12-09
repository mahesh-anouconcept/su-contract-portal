<?php

namespace App\Enums;

/** The "Who orders here?" answer on an account. */
enum WhoOrders: string
{
    case People = 'people';
    case Others = 'others';
    case Both = 'both';
    case None = 'none';
}
