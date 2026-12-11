<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/** Who paid for the range (company account, allowance, staff card), from the spend report split. */
class WhoPaid extends Widget
{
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
        $paid = app(StaffDashboardFigures::class)->whoPaid($this->period());

        return ['rows' => [
            ['label' => 'Company account', 'cents' => $paid['company']],
            ['label' => 'Allowance', 'cents' => $paid['allowance']],
            ['label' => 'Staff card', 'cents' => $paid['card']],
        ], 'total' => $paid['company'] + $paid['allowance'] + $paid['card']];
    }
}
