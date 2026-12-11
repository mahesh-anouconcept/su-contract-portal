<?php

namespace App\Filament\Staff\Widgets\Concerns;

/**
 * The dashboard's charts (Figma "Chart / Line", sparklines, donut), drawn as SVG on the server so no chart script
 * is needed. Lines are monotone curves (Fritsch–Carlson): they never dip below zero or overshoot a peak between two
 * days. Money arrives in whole cents and is only turned into rounded dollars for display.
 */
trait DrawsDashboardCharts
{
    /** Whole dollars for display, like $9,412 or −$1,284 (a true minus sign). */
    protected static function wholeDollars(int $cents): string
    {
        $dollars = number_format(abs(intdiv($cents + ($cents >= 0 ? 50 : -50), 100)));

        return ($cents < 0 && $dollars !== '0' ? '−' : '').'$'.$dollars;
    }

    /** Short dollars for chart scales and the donut middle, like $950, $12k or $1.2m. */
    protected static function shortDollars(int $cents): string
    {
        $dollars = $cents / 100;

        return match (true) {
            $dollars >= 1_000_000 => '$'.rtrim(rtrim(number_format($dollars / 1_000_000, 1), '0'), '.').'m',
            $dollars >= 1_000 => '$'.rtrim(rtrim(number_format($dollars / 1_000, 1), '0'), '.').'k',
            default => '$'.number_format($dollars),
        };
    }

    /**
     * The line and the closed area under it, in a box $width by $height with 0 at the bottom and $max at the top.
     *
     * @param  list<int|float>  $values
     * @return array{line: string, area: string}
     */
    protected static function smoothPath(array $values, float $max, float $width, float $height): array
    {
        $count = count($values);

        if ($count === 0) {
            return ['line' => '', 'area' => ''];
        }

        $max = $max > 0 ? $max : 1.0;
        $points = [];

        foreach ($values as $i => $value) {
            $x = $count === 1 ? $width / 2 : $i * $width / ($count - 1);
            $points[] = [$x, $height - min(max($value, 0), $max) / $max * $height];
        }

        if ($count === 1) {
            $line = sprintf('M0 %.2F L%.2F %.2F', $points[0][1], $width, $points[0][1]);

            return ['line' => $line, 'area' => $line.sprintf(' L%.2F %.2F L0 %.2F Z', $width, $height, $height)];
        }

        $tangents = self::tangents($points);
        $line = sprintf('M%.2F %.2F', $points[0][0], $points[0][1]);

        for ($i = 0; $i < $count - 1; $i++) {
            [$x0, $y0] = $points[$i];
            [$x1, $y1] = $points[$i + 1];
            $step = ($x1 - $x0) / 3;
            $line .= sprintf(' C%.2F %.2F %.2F %.2F %.2F %.2F', $x0 + $step, $y0 + $tangents[$i] * $step, $x1 - $step, $y1 - $tangents[$i + 1] * $step, $x1, $y1);
        }

        return ['line' => $line, 'area' => $line.sprintf(' L%.2F %.2F L0 %.2F Z', $width, $height, $height)];
    }

    /**
     * A round top for a chart's scale: the smallest of 1, 2, 2.5 or 5 times a power of ten, times $steps, that is
     * at least $max.
     */
    protected static function niceMax(float $max, int $steps = 4): float
    {
        if ($max <= 0) {
            return (float) $steps;
        }

        $raw = $max / $steps;
        $power = 10 ** floor(log10($raw));

        foreach ([1, 2, 2.5, 5, 10] as $factor) {
            if ($factor * $power >= $raw) {
                return $factor * $power * $steps;
            }
        }

        return 10 * $power * $steps;
    }

    /**
     * @param  list<array{float, float}>  $points
     * @return list<float>
     */
    private static function tangents(array $points): array
    {
        $count = count($points);
        $slopes = [];

        for ($i = 0; $i < $count - 1; $i++) {
            $slopes[] = ($points[$i + 1][1] - $points[$i][1]) / ($points[$i + 1][0] - $points[$i][0]);
        }

        $tangents = [$slopes[0]];

        for ($i = 1; $i < $count - 1; $i++) {
            $tangents[] = $slopes[$i - 1] * $slopes[$i] <= 0 ? 0.0 : ($slopes[$i - 1] + $slopes[$i]) / 2;
        }

        $tangents[] = $slopes[$count - 2];

        for ($i = 0; $i < $count - 1; $i++) {
            if ($slopes[$i] == 0) {
                $tangents[$i] = 0.0;
                $tangents[$i + 1] = 0.0;

                continue;
            }

            $a = $tangents[$i] / $slopes[$i];
            $b = $tangents[$i + 1] / $slopes[$i];
            $sum = $a * $a + $b * $b;

            if ($sum > 9) {
                $scale = 3 / sqrt($sum);
                $tangents[$i] = $scale * $a * $slopes[$i];
                $tangents[$i + 1] = $scale * $b * $slopes[$i];
            }
        }

        return $tangents;
    }
}
