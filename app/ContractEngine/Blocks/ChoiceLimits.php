<?php

namespace App\ContractEngine\Blocks;

/** Shared limits for lists of plain choices, so no block can hold an unbounded list. */
final class ChoiceLimits
{
    public const MAX_CHOICES = 50;
}
