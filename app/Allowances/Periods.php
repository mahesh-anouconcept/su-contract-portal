<?php

namespace App\Allowances;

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
    public static function anchor(AllowanceTerms $terms, Membership $person): CarbonImmutable
    {
        if ($terms->resetBasis === AllowanceTerms::FIXED_DATE && $terms->anchorDate !== null) {
            return $terms->anchorDate;
        }

        return $person->started_on === null ? self::today() : self::date($person->started_on);
    }

    /** The end date of an allowance that never resets: the "next period" never comes. */
    public const NEVER = '9999-12-31';

    /**
     * The period an account holds on $date: the one that contains it, or, for an allowance that never resets, the whole contract from the
     * anchor (the person's start date) with no end.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function window(AllowanceTerms $terms, CarbonImmutable $anchor, CarbonImmutable $date): array
    {
        if ($terms->neverResets()) {
            return [$anchor->lessThanOrEqualTo($date) ? $anchor : $date, self::date(self::NEVER)];
        }

        return self::containing($anchor, $terms->periodMonths, $date);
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
