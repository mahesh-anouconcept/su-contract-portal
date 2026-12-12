<?php

namespace App\Support;

/** The Figma avatar colours. A contract has no colour of its own yet, so each takes one by its id, the same everywhere. */
final class ContractColour
{
    private const COLOURS = ['#0e6e6e', '#2451c2', '#a15c07', '#5b3cc4', '#475467'];

    public static function hex(int $contractId): string
    {
        return self::COLOURS[$contractId % count(self::COLOURS)];
    }
}
