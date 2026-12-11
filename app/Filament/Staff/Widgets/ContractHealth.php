<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Lunar\InitialsAvatarProvider;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/** Live and ending contracts, soonest ending first, with the approvals and overdue invoices waiting in each. */
class ContractHealth extends Widget
{
    use ReadsDashboardFilters;

    /** Contracts have no colour of their own yet, so each gets one of the Figma avatar colours by its id. */
    private const AVATAR_COLOURS = ['#0e6e6e', '#2451c2', '#a15c07', '#5b3cc4', '#475467'];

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
                'colour' => self::AVATAR_COLOURS[$row['id'] % count(self::AVATAR_COLOURS)],
                'tone' => match ($row['status']->color()) {
                    'success' => 'success',
                    'warning' => 'warning',
                    'danger' => 'danger',
                    default => 'neutral',
                },
            ], app(StaffDashboardFigures::class)->contractHealth($this->period())),
            'all' => ContractList::getUrl(),
            'showWaiting' => DashboardAccess::approvals(),
            'showOverdue' => DashboardAccess::invoices(),
        ];
    }
}
