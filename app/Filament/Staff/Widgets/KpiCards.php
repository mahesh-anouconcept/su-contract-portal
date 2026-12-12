<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Widgets\Concerns\DrawsDashboardCharts;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Lunar\Staff\Cents;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/**
 * Sales ex GST, orders and average order value for the range, each with the change against the range before and a
 * sparkline of the range by day, and what is owed (Figma "KPI card").
 */
class KpiCards extends Widget
{
    use DrawsDashboardCharts;
    use ReadsDashboardFilters;

    /** Sparkline box, in SVG units (Figma: 224 by 36). */
    private const SPARK_WIDTH = 224;

    private const SPARK_HEIGHT = 36;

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
        $figures = app(StaffDashboardFigures::class);
        $kpis = $figures->kpis($period);
        $prior = 'prior '.$period->days().' '.($period->days() === 1 ? 'day' : 'days');
        $cards = [];

        if (DashboardAccess::orders()) {
            $trend = $figures->trend($period);
            $average = array_map(fn (int $cents, int $orders): int => $orders === 0 ? 0 : intdiv($cents, $orders), $trend['sales'], $trend['orders']);

            $cards[] = ['key' => 'sales', 'label' => 'Net sales (ex GST)', 'value' => Cents::format($kpis['sales']['cents']), 'change' => $kpis['sales']['change'], 'note' => 'vs '.self::wholeDollars($kpis['sales']['previous_cents']).' '.$prior, 'spark' => $this->spark($trend['sales'])];
            $cards[] = ['key' => 'orders', 'label' => 'Orders', 'value' => number_format($kpis['orders']['count']), 'change' => $kpis['orders']['change'], 'note' => 'vs '.number_format($kpis['orders']['previous']).' '.$prior, 'spark' => $this->spark($trend['orders'])];
            $cards[] = ['key' => 'average', 'label' => 'Average order value', 'value' => Cents::format($kpis['average']['cents']), 'change' => $kpis['average']['change'], 'note' => 'vs '.Cents::format($kpis['average']['previous_cents']).' '.$prior, 'spark' => $this->spark($average)];
        }

        if (DashboardAccess::invoices()) {
            $cards[] = ['key' => 'receivables', 'label' => 'Open receivables', 'value' => Cents::format($kpis['receivables']['cents']), 'change' => null, 'note' => $kpis['receivables']['count'].' open '.($kpis['receivables']['count'] === 1 ? 'invoice' : 'invoices'), 'spark' => null];
        }

        return ['cards' => $cards, 'sparkWidth' => self::SPARK_WIDTH, 'sparkHeight' => self::SPARK_HEIGHT];
    }

    /**
     * @param  list<int>  $values
     * @return array{line: string, area: string}|null nothing to draw when every day is zero
     */
    private function spark(array $values): ?array
    {
        $max = $values === [] ? 0 : max($values);

        return $max <= 0 ? null : self::smoothPath($values, $max * 1.1, self::SPARK_WIDTH, self::SPARK_HEIGHT);
    }
}
