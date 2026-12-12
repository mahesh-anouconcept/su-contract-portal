<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Widgets\Concerns\DrawsDashboardCharts;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\DashboardPeriod;
use App\Reports\StaffDashboardFigures;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Override;

/**
 * "Sales over time" (Figma "Sales chart card"): net sales ex GST for the range as a smooth line, the range before
 * it dashed, and who paid underneath. The total covers every contract the person may see (or the chosen one).
 */
class SalesByContractChart extends Widget
{
    use DrawsDashboardCharts;
    use ReadsDashboardFilters;

    /** Plot box in SVG units; the SVG stretches to the card, lines keep their width. */
    private const WIDTH = 1000;

    private const HEIGHT = 192;

    private const STEPS = 4;

    protected static bool $isLazy = false;

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 2;

    protected string $view = 'filament.staff.dashboard.sales-chart';

    public static function canView(): bool
    {
        return DashboardAccess::orders();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $period = $this->period();
        $figures = app(StaffDashboardFigures::class);
        $now = $figures->trend($period);
        $before = array_slice($figures->trend($period->previous())['sales'], 0, count($now['sales']));
        $top = self::niceMax((float) max([0, ...$now['sales'], ...$before]), self::STEPS);
        $daily = strlen($now['dates'][0] ?? '') === 10;
        $paid = $figures->whoPaid($period);
        $last = count($now['sales']) - 1;

        return [
            'caption' => 'Ex GST · '.($daily ? 'daily' : 'monthly').' · '.$period->label().' vs the '.$period->days().' days before',
            'line' => self::smoothPath($now['sales'], $top, self::WIDTH, self::HEIGHT),
            'prior' => self::smoothPath($before, $top, self::WIDTH, self::HEIGHT)['line'],
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'scale' => array_map(fn (int $step): string => self::shortDollars((int) round($top * $step / self::STEPS)), range(self::STEPS, 0)),
            'ticks' => array_values(array_unique(array_map(fn (int $i): int => (int) round($i * $last / 4), range(0, $last > 0 ? 4 : 0)))),
            'labels' => $now['labels'],
            'points' => array_map(fn (int $i, string $date, int $cents, int $orders): array => [
                'x' => $last > 0 ? round($i / $last * 100, 3) : 50,
                'y' => round(100 - min($cents, $top) / $top * 100, 3),
                'date' => $daily ? CarbonImmutable::createFromFormat('Y-m-d', $date, DashboardPeriod::TZ)->format('D d/m/Y') : CarbonImmutable::createFromFormat('Y-m-d', $date.'-01', DashboardPeriod::TZ)->format('F Y'),
                'text' => self::wholeDollars($cents).' · '.number_format($orders).' '.($orders === 1 ? 'order' : 'orders'),
            ], array_keys($now['dates']), $now['dates'], $now['sales'], $now['orders']),
            'payers' => [
                ['label' => 'Company account', 'value' => self::wholeDollars($paid['company'])],
                ['label' => 'Allowance', 'value' => self::wholeDollars($paid['allowance'])],
                ['label' => 'Staff card', 'value' => self::wholeDollars($paid['card'])],
                ['label' => 'Refunds', 'value' => self::wholeDollars(-$paid['refunded'])],
            ],
        ];
    }
}
