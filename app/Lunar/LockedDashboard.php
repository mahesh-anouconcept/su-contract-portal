<?php

namespace App\Lunar;

use App\Filament\Staff\Widgets\ContractHealth;
use App\Filament\Staff\Widgets\KpiCards;
use App\Filament\Staff\Widgets\NeedsAttention;
use App\Filament\Staff\Widgets\OrdersByContract;
use App\Filament\Staff\Widgets\RecentActivity;
use App\Filament\Staff\Widgets\SalesByContractChart;
use App\Filament\Staff\Widgets\StaffDashboardHeader;
use App\Filament\Staff\Widgets\TopProducts;
use App\Filament\Staff\Widgets\WhoPaid;
use Lunar\Admin\Support\Extending\BaseExtension;

/**
 * Lunar's dashboard widgets read every order and product, so they stay off. The dashboard shows only
 * our own widgets (Redesign R2), which read through the staff contract limit.
 */
final class LockedDashboard extends BaseExtension
{
    /**
     * @param  array<class-string>  $widgets
     * @return array<class-string>
     */
    public function getWidgets(array $widgets): array
    {
        return [StaffDashboardHeader::class, KpiCards::class, NeedsAttention::class, SalesByContractChart::class, ContractHealth::class, RecentActivity::class, OrdersByContract::class, WhoPaid::class, TopProducts::class];
    }
}
