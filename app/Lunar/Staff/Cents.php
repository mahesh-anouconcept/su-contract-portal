<?php

namespace App\Lunar\Staff;

use InvalidArgumentException;

/** Dollars typed on a staff screen to integer cents and back, by string arithmetic (no floats). */
final class Cents
{
    public static function fromDollars(string $dollars): int
    {
        if (preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/', trim($dollars), $match) !== 1) {
            throw new InvalidArgumentException('Enter a price in dollars, like 12.50.');
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '0', 2, '0');
    }

    public static function decimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function format(int $cents): string
    {
        return '$'.number_format(intdiv($cents, 100)).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
