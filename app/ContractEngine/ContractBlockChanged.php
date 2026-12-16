<?php

namespace App\ContractEngine;

use Illuminate\Support\Carbon;

/**
 * Someone else saved the same block since this person's screen loaded it. Carries who saved last and
 * when, so the editor can show their value beside what the person typed.
 */
class ContractBlockChanged extends ContractRulesRefused
{
    public function __construct(public readonly ?string $savedBy = null, public readonly ?Carbon $savedAt = null)
    {
        parent::__construct('Someone else changed this block. Reload it to see their change.');
    }
}
