<?php

namespace App\Enums;

enum ContractStatus: string
{
    case Draft = 'draft';
    case Live = 'live';
    case Ending = 'ending';
    case Ended = 'ended';
    case Archived = 'archived';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** The Filament badge colour for this status. */
    public function color(): string
    {
        return match ($this) {
            self::Live => 'success',
            self::Draft, self::Archived => 'gray',
            self::Ending => 'warning',
            self::Ended => 'danger',
        };
    }
}
