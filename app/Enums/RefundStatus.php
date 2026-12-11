<?php

namespace App\Enums;

enum RefundStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Done = 'done';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Refund pending',
            self::Sent => 'Refund sent',
            self::Done => 'Refunded',
            self::Failed => 'Refund failed',
        };
    }

    /** The Filament badge colour for this status. */
    public function color(): string
    {
        return match ($this) {
            self::Pending, self::Sent => 'warning',
            self::Done => 'success',
            self::Failed => 'danger',
        };
    }
}
