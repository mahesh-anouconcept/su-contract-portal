<?php

namespace App\Reports;

use App\Auth\StaffContracts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * The dashboard's date range and contract filter, checked before any query runs. Whatever arrives in
 * the address (Filament does not validate it) is turned into a known preset or a valid custom range, and a
 * contract the person may not see is dropped. Days are Sydney days; the bounds are given in UTC for queries.
 */
final readonly class DashboardPeriod
{
    public const TZ = 'Australia/Sydney';

    public const DEFAULT = '30d';

    /** @var array<string, string> */
    public const PRESETS = [
        'today' => 'Today',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'fy' => 'This financial year',
        'custom' => 'Custom range',
    ];

    /** The longest custom range, in days. */
    public const MAX_DAYS = 400;

    private function __construct(
        public string $range,
        public CarbonImmutable $from,
        public CarbonImmutable $until,
        public ?int $contractId,
    ) {}

    /** Reads the raw address values; anything invalid falls back to the default range and no contract. */
    public static function from(mixed $range, mixed $from = null, mixed $until = null, mixed $contract = null): self
    {
        $now = CarbonImmutable::now(self::TZ);
        $today = $now->startOfDay();
        $range = is_string($range) && array_key_exists($range, self::PRESETS) ? $range : self::DEFAULT;

        [$start, $end] = match ($range) {
            'today' => [$today, $today],
            '7d' => [$today->subDays(6), $today],
            'this_month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'fy' => [self::financialYearStart($today), $today],
            'custom' => self::custom($from, $until, $today) ?? [$today->subDays(29), $today],
            default => [$today->subDays(29), $today],
        };

        if ($range === 'custom' && self::custom($from, $until, $today) === null) {
            $range = self::DEFAULT;
        }

        // The address holds the contract's slug; a code path may pass the id. Either way only a contract the person may see counts.
        $contractId = match (true) {
            is_int($contract) => StaffContracts::allows(StaffContracts::signedIn(), $contract) ? $contract : null,
            default => StaffContracts::findBySlug($contract)?->id,
        };

        return new self($range, $start, $end, $contractId);
    }

    /** The financial year starts on 01/07. */
    private static function financialYearStart(CarbonImmutable $today): CarbonImmutable
    {
        $year = $today->month >= 7 ? $today->year : $today->year - 1;

        return CarbonImmutable::create($year, 7, 1, 0, 0, 0, self::TZ);
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null */
    private static function custom(mixed $from, mixed $until, CarbonImmutable $today): ?array
    {
        $start = self::day($from);
        $end = self::day($until);

        if ($start === null || $end === null || $start->gt($end) || $end->gt($today) || $start->diffInDays($end) > self::MAX_DAYS) {
            return null;
        }

        return [$start, $end];
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('Y-m-d', $value, self::TZ);

        return $day instanceof CarbonImmutable && $day->format('Y-m-d') === $value ? $day->startOfDay() : null;
    }

    /** Start of the range, as UTC. */
    public function startUtc(): Carbon
    {
        return Carbon::instance($this->from->startOfDay())->utc();
    }

    /** End of the range, as UTC. */
    public function endUtc(): Carbon
    {
        return Carbon::instance($this->until->endOfDay())->utc();
    }

    /** Days in the range, counting both ends. */
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->until) + 1;
    }

    /** The range of the same length straight before this one. */
    public function previous(): self
    {
        $days = $this->days();

        return new self('previous', $this->from->subDays($days), $this->from->subDay(), $this->contractId);
    }

    public function label(): string
    {
        return $this->from->format('d/m/Y').($this->days() > 1 ? ' to '.$this->until->format('d/m/Y') : '');
    }
}
