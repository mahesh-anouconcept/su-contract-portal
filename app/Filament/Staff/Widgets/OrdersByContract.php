<?php

namespace App\Filament\Staff\Widgets;

use App\Auth\StaffContracts;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\StaffDashboardFigures;
use App\Support\ContractColour;
use Filament\Widgets\Widget;
use Override;

/** Orders for each contract in the range, as bars (Figma "Chart / Bar"): the four biggest, then the rest added together. */
class OrdersByContract extends Widget
{
    use ReadsDashboardFilters;

    private const SHOWN = 4;

    protected static bool $isLazy = false;

    protected static ?int $sort = 6;

    protected int|string|array $columnSpan = 1;

    protected string $view = 'filament.staff.dashboard.orders-by-contract';

    public static function canView(): bool
    {
        return DashboardAccess::orders();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $totals = array_filter(app(StaffDashboardFigures::class)->contractTotals($this->period()), fn (array $row): bool => $row['orders'] > 0);
        $names = StaffContracts::query()->whereKey(array_keys($totals))->pluck('name', 'id');
        $rows = [];

        foreach (array_slice($totals, 0, self::SHOWN, true) as $id => $row) {
            $rows[] = ['label' => (string) ($names[$id] ?? 'Contract '.$id), 'orders' => $row['orders'], 'colour' => ContractColour::hex($id)];
        }

        $rest = array_slice($totals, self::SHOWN, null, true);

        if ($rest !== []) {
            $rows[] = ['label' => 'Other ('.count($rest).')', 'orders' => array_sum(array_column($rest, 'orders')), 'colour' => '#98a2b3'];
        }

        $max = max([1, ...array_column($rows, 'orders')]);

        return ['rows' => array_map(fn (array $row): array => [...$row, 'width' => round($row['orders'] / $max * 100, 2)], $rows)];
    }
}
