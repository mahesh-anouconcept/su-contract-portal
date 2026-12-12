<?php

namespace App\Lunar;

use Illuminate\Contracts\Support\Htmlable;
use Lunar\Admin\Filament\Pages\Dashboard;

/**
 * Lunar's dashboard at `/admin/dashboard`. The panel root `/admin` is the staff sign-in page.
 * Same page, same route name (`pages.dashboard`), same widget hook (LockedDashboard).
 */
final class StaffDashboard extends Dashboard
{
    protected static string $routePath = '/dashboard';

    protected static ?string $slug = 'dashboard';

    protected static ?string $navigationLabel = 'Home';

    /** Figma 13:2 has no page title: the greeting in the first widget is the heading. */
    public function getHeading(): string|Htmlable
    {
        return '';
    }
}
