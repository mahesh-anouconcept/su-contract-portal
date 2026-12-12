<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\StaffActivityLog;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Lunar\InitialsAvatarProvider;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Illuminate\Support\Str;
use Override;

/** The newest changes in the contracts the person may see, as plain sentences with the person's initials. */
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
        return [
            'rows' => array_map(fn (array $row): array => [
                ...$row,
                'initials' => InitialsAvatarProvider::initials($row['actor']),
                'rest' => Str::startsWith($row['text'], $row['actor']) ? Str::after($row['text'], $row['actor']) : ' '.$row['text'],
            ], app(StaffDashboardFigures::class)->recentActivity($this->period(), null, 5)),
            'all' => StaffActivityLog::getUrl(),
        ];
    }
}
