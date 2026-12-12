<?php

namespace App\Lunar;

use Lunar\Admin\Filament\Pages\Dashboard;
use Lunar\Admin\Filament\Resources\StaffResource;
use Lunar\Admin\LunarPanelManager;

/**
 * Lunar's panel without Lunar's own staff screens (StaffResource and its access-control page).
 * Staff and roles are managed only by our audited screens and actions.
 */
final class PanelManager extends LunarPanelManager
{
    /** @return array<class-string> */
    public static function getPages(): array
    {
        return array_map(fn (string $page): string => $page === Dashboard::class ? StaffDashboard::class : $page, parent::getPages());
    }

    /** @return array<class-string> */
    public static function getResources(): array
    {
        return array_values(array_diff(parent::getResources(), [StaffResource::class]));
    }
}
