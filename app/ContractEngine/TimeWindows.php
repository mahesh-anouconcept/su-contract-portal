<?php

namespace App\ContractEngine;

use App\Models\ContractVersion;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * A contract version's time windows. Day-based windows are counted on the Australia/Sydney
 * calendar (so daylight saving never shifts them by an hour); every result is returned in UTC,
 * ready to store.
 */
final class TimeWindows
{
    public const ZONE = 'Australia/Sydney';

    /** @param  array<string, int>  $windows */
    private function __construct(private readonly array $windows) {}

    public static function of(ContractVersion $version): self
    {
        return new self($version->snapshot['windows']);
    }

    /** The order can be changed until this time, or until dispatch if that comes first. */
    public function editClosesAt(DateTimeInterface $submittedAt, ?DateTimeInterface $dispatchedAt = null): CarbonImmutable
    {
        $closes = CarbonImmutable::instance($submittedAt)->utc()->addHours($this->windows['order_edit_hours']);

        return $dispatchedAt !== null && $closes->gt($dispatchedAt) ? CarbonImmutable::instance($dispatchedAt)->utc() : $closes;
    }

    /** An order still waiting for approval expires at this time: the same Sydney clock time, N days on. */
    public function approvalExpiresAt(DateTimeInterface $submittedAt): CarbonImmutable
    {
        return CarbonImmutable::instance($submittedAt)->setTimezone(self::ZONE)->addDays($this->windows['approval_expiry_days'])->utc();
    }

    /** Returns and exchanges are accepted until the end of the Sydney day, N days after delivery. */
    public function returnClosesAt(DateTimeInterface $deliveredAt): CarbonImmutable
    {
        return $this->endOfSydneyDayAfter($deliveredAt, $this->windows['return_days']);
    }

    /** The cover window ends at the end of the Sydney day, N days after delivery. */
    public function coverEndsAt(DateTimeInterface $deliveredAt): CarbonImmutable
    {
        return $this->endOfSydneyDayAfter($deliveredAt, $this->windows['cover_days']);
    }

    /** @return array<string, int> */
    public function all(): array
    {
        return $this->windows;
    }

    private function endOfSydneyDayAfter(DateTimeInterface $at, int $days): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(self::ZONE)->addDays($days)->endOfDay()->utc();
    }
}
