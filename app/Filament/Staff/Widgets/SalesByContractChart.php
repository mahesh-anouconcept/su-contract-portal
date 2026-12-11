<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\ChartWidget;
use Override;

/** Sales ex GST over time, one line for each of the biggest contracts the person may see (Filament's built-in chart). */
class SalesByContractChart extends ChartWidget
{
    use ReadsDashboardFilters;

    /** @var list<string> navy first, then the brand and supporting colours */
    private const COLOURS = ['#1E2A5E', '#8FB949', '#2A9D8F', '#E9A23B', '#7C5CBF', '#D1495B', '#8A94A6'];

    protected static bool $isLazy = false;

    protected static ?int $sort = 3;

    protected ?string $heading = 'Sales over time';

    protected ?string $description = 'Ex GST, by contract';

    protected ?string $maxHeight = '300px';

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 1;

    public static function canView(): bool
    {
        return DashboardAccess::orders();
    }

    /** @return array<string, mixed> a flat zero line for quiet days, never a dip below zero */
    #[Override]
    protected function getOptions(): array
    {
        return [
            'scales' => ['y' => ['beginAtZero' => true, 'min' => 0], 'x' => ['grid' => ['display' => false]]],
            'plugins' => ['legend' => ['position' => 'bottom']],
            'interaction' => ['mode' => 'index', 'intersect' => false],
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getData(): array
    {
        $series = app(StaffDashboardFigures::class)->salesByContract($this->period());

        return [
            'labels' => $series['labels'],
            'datasets' => array_map(fn (array $set, int $i): array => [
                'label' => $set['label'],
                'data' => $set['data'],
                'borderColor' => self::COLOURS[$i % count(self::COLOURS)],
                'backgroundColor' => self::COLOURS[$i % count(self::COLOURS)].'26',
                'fill' => true,
                'tension' => 0.3,
                'cubicInterpolationMode' => 'monotone',
                'borderWidth' => 2,
                'pointRadius' => 0,
            ], $series['datasets'], array_keys($series['datasets'])),
        ];
    }
}
