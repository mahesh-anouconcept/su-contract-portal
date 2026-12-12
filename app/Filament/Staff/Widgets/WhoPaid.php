<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Widgets\Concerns\DrawsDashboardCharts;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/** Who paid for the range (company account, allowance, staff card), from the spend report split, as a donut. */
class WhoPaid extends Widget
{
    use DrawsDashboardCharts;
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 6;

    protected int|string|array $columnSpan = 1;

    protected string $view = 'filament.staff.dashboard.who-paid';

    public static function canView(): bool
    {
        return DashboardAccess::orders();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $period = $this->period();
        $paid = app(StaffDashboardFigures::class)->whoPaid($period);
        $rows = [
            ['label' => 'Company account', 'cents' => $paid['company'], 'colour' => '#242256'],
            ['label' => 'Allowance', 'cents' => $paid['allowance'], 'colour' => '#8fb949'],
            ['label' => 'Staff card', 'cents' => $paid['card'], 'colour' => '#2a9d8f'],
        ];
        $total = array_sum(array_map(fn (array $row): int => max(0, $row['cents']), $rows));
        $start = 0.0;

        foreach ($rows as $i => $row) {
            $share = $total > 0 ? max(0, $row['cents']) / $total : 0.0;
            $rows[$i] += [
                'value' => self::wholeDollars($row['cents']),
                'percent' => (int) round($share * 100),
                // Arc length along a circle of circumference 100, with a 2-degree gap after each part (Figma).
                'arc' => max(0.0, $share * 100 - ($share > 0 && $share < 1 ? 100 * 2 / 360 : 0)),
                'start' => $start,
            ];
            $start += $share * 100;
        }

        return ['rows' => $rows, 'total' => self::shortDollars($total), 'days' => $period->days()];
    }
}
