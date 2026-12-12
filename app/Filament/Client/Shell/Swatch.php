<?php

namespace App\Filament\Client\Shell;

/** The dot colour for a colour name on a product card or picker. Unknown names get a neutral grey, never a guess. */
final class Swatch
{
    private const HEX = [
        'navy' => '#242256', 'white' => '#ffffff', 'black' => '#0e1726', 'charcoal' => '#344054', 'grey' => '#98a2b3', 'gray' => '#98a2b3',
        'stone' => '#98a2b3', 'teal' => '#1a9a9a', 'red' => '#b42323', 'green' => '#1f7a42', 'blue' => '#2451c2', 'royal' => '#2451c2',
        'maroon' => '#7a1f2b', 'burgundy' => '#7a1f2b', 'sky' => '#7fb3e8', 'khaki' => '#b5a47a', 'tan' => '#b5a47a', 'orange' => '#d98a0b',
        'yellow' => '#e8c547', 'pink' => '#e58aa8', 'purple' => '#5b3cc4', 'brown' => '#6b4a2f', 'cream' => '#f3ead2',
    ];

    public static function hex(string $name): string
    {
        return self::HEX[strtolower(trim($name))] ?? '#d0d5dd';
    }
}
