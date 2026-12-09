<?php

namespace App\Enums;

enum ContractStatus: string
{
    case Draft = 'draft';
    case Live = 'live';
    case Ending = 'ending';
    case Ended = 'ended';
    case Archived = 'archived';
}
