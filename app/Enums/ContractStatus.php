<?php

namespace App\Enums;

enum ContractStatus: string
{
    case Draft = 'draft';
    case Live = 'live';
    case Ending = 'ending';
    case Suspended = 'suspended';
    case Ended = 'ended';
    case Archived = 'archived';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Statuses whose people may sign in: the portal stays open while ordering may be paused or ending. */
    public const SIGN_IN = [self::Live, self::Ending, self::Suspended];

    /** The Filament badge colour for this status. */
    public function color(): string
    {
        return match ($this) {
            self::Live => 'success',
            self::Draft, self::Archived => 'gray',
            self::Ending, self::Suspended => 'warning',
            self::Ended => 'danger',
        };
    }
}
