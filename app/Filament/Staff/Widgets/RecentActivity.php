<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\StaffActivityLog;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/** The newest changes in the contracts the person may see, as plain sentences. */
class RecentActivity extends Widget
{
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 8;

    protected int|string|array $columnSpan = 1;

    protected string $view = 'filament.staff.dashboard.recent-activity';

    public static function canView(): bool
    {
        return DashboardAccess::activity();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        return ['rows' => app(StaffDashboardFigures::class)->recentActivity($this->period()), 'all' => StaffActivityLog::getUrl()];
    }
}
