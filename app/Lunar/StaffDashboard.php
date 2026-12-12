<?php

namespace App\Lunar;

use Lunar\Admin\Filament\Pages\Dashboard;

/**
 * Lunar's dashboard at `/admin/dashboard`. The panel root `/admin` is the staff sign-in page.
 * Same page, same route name (`pages.dashboard`), same widget hook (LockedDashboard).
 */
final class StaffDashboard extends Dashboard
{
    protected static string $routePath = '/dashboard';

    protected static ?string $slug = 'dashboard';
}
