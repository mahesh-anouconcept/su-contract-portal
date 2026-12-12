<?php

namespace App\Filament\Staff\Widgets;

use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Lunar\InitialsAvatarProvider;
use App\Reports\StaffDashboardFigures;
use App\Support\ContractColour;
use Filament\Widgets\Widget;
use Override;

/** Live and ending contracts, soonest ending first, with the approvals and overdue invoices waiting in each. */
class ContractHealth extends Widget
{
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 2;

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
            'rows' => array_map(fn (array $row): array => [
                ...$row,
                'initials' => InitialsAvatarProvider::initials($row['name']),
                'colour' => ContractColour::hex($row['id']),
                'tone' => $row['payment_failed'] ? 'danger' : match ($row['status']->color()) {
                    'success' => 'success',
                    'warning' => 'warning',
                    'danger' => 'danger',
                    default => 'neutral',
                },
                'state' => match (true) {
                    $row['payment_failed'] => 'Payment failed',
                    $row['status'] === ContractStatus::Live => 'Active',
                    default => $row['status']->label(),
                },
                'sub' => match (true) {
                    $row['version'] !== null && $row['status'] !== ContractStatus::Draft => 'Version '.$row['version'].' · since '.$row['since']->format('d/m/Y'),
                    ! $row['has_admin'] => 'No main admin yet',
                    default => 'Set-up started '.$row['created_on']->format('d/m/Y'),
                },
            ], app(StaffDashboardFigures::class)->contractHealth($this->period())),
            'all' => ContractList::getUrl(),
            'showOrders' => DashboardAccess::orders(),
            'showWaiting' => DashboardAccess::approvals(),
        ];
    }
}
