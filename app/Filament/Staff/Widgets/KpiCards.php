<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Lunar\Staff\Cents;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/** Sales ex GST, orders and average order value for the range with the change against the range before, and what is owed. */
class KpiCards extends Widget
{
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.staff.dashboard.kpi-cards';

    public static function canView(): bool
    {
        return DashboardAccess::orders() || DashboardAccess::invoices();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $period = $this->period();
        $kpis = app(StaffDashboardFigures::class)->kpis($period);
        $cards = [];

        if (DashboardAccess::orders()) {
            $cards[] = ['key' => 'sales', 'label' => 'Net sales (ex GST)', 'value' => Cents::format($kpis['sales']['cents']), 'change' => $kpis['sales']['change'], 'note' => Cents::format($kpis['sales']['gross_cents']).' with GST, after refunds'];
            $cards[] = ['key' => 'orders', 'label' => 'Orders', 'value' => number_format($kpis['orders']['count']), 'change' => $kpis['orders']['change']];
            $cards[] = ['key' => 'average', 'label' => 'Average order value', 'value' => Cents::format($kpis['average']['cents']), 'change' => $kpis['average']['change']];
        }

        if (DashboardAccess::invoices()) {
            $cards[] = ['key' => 'receivables', 'label' => 'Open receivables', 'value' => Cents::format($kpis['receivables']['cents']), 'change' => null, 'note' => $kpis['receivables']['count'].' open invoices'];
        }

        return ['cards' => $cards, 'period' => $period];
    }
}
