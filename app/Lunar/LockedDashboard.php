<?php

namespace App\Lunar;

use App\Filament\Staff\Widgets\StaffHomeTiles;
use Lunar\Admin\Support\Extending\BaseExtension;

/**
 * Lunar's dashboard widgets read every order and product, so they stay off. The dashboard shows only
 * our own home tiles (Task 11B), which read through the staff contract limit.
 */
final class LockedDashboard extends BaseExtension
{
    /**
     * @param  array<class-string>  $widgets
     * @return array<class-string>
     */
    public function getWidgets(array $widgets): array
    {
        return [StaffHomeTiles::class];
    }
}
