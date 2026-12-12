<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/** The newest orders in the contracts the person may see. */
class LatestOrders extends Widget
{
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 1;

    protected string $view = 'filament.staff.dashboard.latest-orders';

    public static function canView(): bool
    {
        return DashboardAccess::orders();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $orders = app(StaffDashboardFigures::class)->latestOrders($this->period(), null, 5);

        return [
            'rows' => $orders->map(fn (OrderDetail $order): array => [
                'url' => OrderDeskRecord::getUrl(['order' => $order->order_id]),
                'number' => '#'.$order->order_id,
                'contract' => $order->contract?->name,
                'person' => $order->wearer?->user->name,
                'state' => $order->state,
                'total' => OrderSummary::dollars($order->employer_total_cents + $order->card_total_cents),
            ])->all(),
            'all' => OrdersDesk::getUrl(),
        ];
    }
}
