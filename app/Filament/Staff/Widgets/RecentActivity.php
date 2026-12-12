<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\StaffActivityLog;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Lunar\InitialsAvatarProvider;
use App\Reports\StaffDashboardFigures;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Str;
use Override;

/** The newest changes in the contracts the person may see, as plain sentences with the person's initials. */
class RecentActivity extends Widget
{
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 5;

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
        $user = Filament::auth()->user();
        $me = $user === null ? null : trim($user->first_name.' '.$user->last_name);

        return [
            'rows' => array_map(function (array $row) use ($me): array {
                $rest = Str::startsWith($row['text'], $row['actor']) ? Str::after($row['text'], $row['actor']) : ' '.$row['text'];
                $you = $me !== null && $row['actor'] === $me;

                return [
                    ...$row,
                    'actor' => $you ? 'You' : $row['actor'],
                    'initials' => InitialsAvatarProvider::initials($row['actor']),
                    'rest' => $rest,
                    'ago' => self::ago($row['when']),
                ];
            }, app(StaffDashboardFigures::class)->recentActivity($this->period(), null, 5)),
            'all' => StaffActivityLog::getUrl(),
        ];
    }

    /** "3 min ago", "1 hr ago", "2 days ago" (Figma 13:585). */
    private static function ago(CarbonImmutable $when): string
    {
        $minutes = (int) $when->diffInMinutes(now(), true);

        return match (true) {
            $minutes < 1 => 'just now',
            $minutes < 60 => $minutes.' min ago',
            $minutes < 1440 => intdiv($minutes, 60).' hr ago',
            default => intdiv($minutes, 1440).' '.($minutes < 2880 ? 'day' : 'days').' ago',
        };
    }
}
