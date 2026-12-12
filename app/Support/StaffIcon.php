<?php

namespace App\Support;

use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * The staff shell's own line icons (Figma "Icon/…", exported from the design file). The files hold stroke
 * "currentColor", so the sidebar's text colour paints them. Only names with a file in resources/svg/staff load.
 */
final class StaffIcon
{
    public static function svg(string $name, ?int $size = null): HtmlString
    {
        $path = resource_path('svg/staff/'.$name.'.svg');

        if (preg_match('/^[a-z-]+$/', $name) !== 1 || ! is_file($path)) {
            throw new InvalidArgumentException("No staff icon called {$name}.");
        }

        $svg = (string) file_get_contents($path);

        if ($size !== null) {
            $svg = preg_replace('/width="\d+" height="\d+"/', 'width="'.$size.'" height="'.$size.'"', $svg, 1) ?? $svg;
        }

        return new HtmlString($svg);
    }
}
