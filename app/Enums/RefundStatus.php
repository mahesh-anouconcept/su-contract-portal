<?php

namespace App\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Done = 'done';
    case Failed = 'failed';
}
