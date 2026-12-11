<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/** Live and ending contracts, soonest ending first, with the approvals and overdue invoices waiting in each. */
class ContractHealth extends Widget
{
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 1;

    protected string $view = 'filament.staff.dashboard.contract-health';

    public static function canView(): bool
    {
        return DashboardAccess::contracts();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        return [
            'rows' => app(StaffDashboardFigures::class)->contractHealth($this->period()),
            'all' => ContractList::getUrl(),
            'showWaiting' => DashboardAccess::approvals(),
            'showOverdue' => DashboardAccess::invoices(),
        ];
    }
}
