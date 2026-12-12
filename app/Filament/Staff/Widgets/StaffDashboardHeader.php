<?php

namespace App\Filament\Staff\Widgets;

use App\Auth\StaffContracts;
use App\Filament\Staff\Pages\StaffReports;
use App\Filament\Staff\Widgets\Concerns\BuildsAttentionTiles;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\DashboardPeriod;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;
use Override;

/** The greeting and the date range and contract filter bar. Every widget below reads the same address values. */
class StaffDashboardHeader extends Widget
{
    use BuildsAttentionTiles;
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.staff.dashboard.header';

    public static function canView(): bool
    {
        return DashboardAccess::any();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $now = Carbon::now(DashboardPeriod::TZ);
        $user = Filament::auth()->user();
        $period = $this->period();

        return [
            'greeting' => ($now->hour < 12 ? 'Good morning' : ($now->hour < 17 ? 'Good afternoon' : 'Good evening')).', '.(string) ($user?->first_name ?: 'there'),
            'today' => $now->format('l d/m/Y'),
            'waiting' => array_sum(array_column($this->attentionTiles($period), 'count')),
            'exportUrl' => StaffReports::canAccess() ? StaffReports::getUrl() : null,
            'period' => $period,
            'presets' => DashboardPeriod::PRESETS,
            'contracts' => StaffContracts::query()->orderBy('name')->pluck('name', 'slug')->all(),
            'chosenContract' => $period->contractId === null ? null : (StaffContracts::slugs()[$period->contractId] ?? null),
            'from' => $period->from->format('Y-m-d'),
            'to' => $period->until->format('Y-m-d'),
        ];
    }
}
