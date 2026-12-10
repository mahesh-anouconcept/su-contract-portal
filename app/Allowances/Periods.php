<?php

namespace App\Allowances;

use App\Models\AllowanceSettings;
use App\Models\Membership;
use Carbon\CarbonImmutable;

/**
 * Allowance period dates. Every date is an Australia/Sydney calendar date. Periods step from an
 * anchor date by whole months, always counted from the anchor (never from the previous period),
 * so the 31st or 29 February never drifts: a period that would start on a missing day starts on
 * the last day of that month instead.
 */
final class Periods
{
    public const TIMEZONE = 'Australia/Sydney';

    /** Today's date in Sydney. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public static function date(mixed $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date instanceof \DateTimeInterface ? $date->format('Y-m-d') : (string) $date, self::TIMEZONE)->startOfDay();
    }

    /** The date periods count from: the person's start date, or the contract's fixed date. */
    public static function anchor(AllowanceSettings $settings, Membership $person): CarbonImmutable
    {
        if ($settings->reset_basis === AllowanceSettings::FIXED_DATE && $settings->anchor_date !== null) {
            return self::date($settings->anchor_date);
        }

        return $person->started_on === null ? self::today() : self::date($person->started_on);
    }

    /**
     * The period containing $date: [start, end), where end is the next period's first day.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function containing(CarbonImmutable $anchor, int $months, CarbonImmutable $date): array
    {
        $elapsed = ($date->year - $anchor->year) * 12 + ($date->month - $anchor->month);
        $step = intdiv($elapsed, $months) - ($elapsed < 0 && $elapsed % $months !== 0 ? 1 : 0);

        while (self::start($anchor, $months, $step)->greaterThan($date)) {
            $step--;
        }

        while (self::start($anchor, $months, $step + 1)->lessThanOrEqualTo($date)) {
            $step++;
        }

        return [self::start($anchor, $months, $step), self::start($anchor, $months, $step + 1)];
    }

    private static function start(CarbonImmutable $anchor, int $months, int $step): CarbonImmutable
    {
        return $anchor->addMonthsNoOverflow($step * $months);
    }
}
