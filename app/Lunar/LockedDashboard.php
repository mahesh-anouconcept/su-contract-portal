<?php

namespace App\Lunar;

use Lunar\Admin\Support\Extending\BaseExtension;

/**
 * Lunar's dashboard widgets read every order and product. Until task 4 scopes staff access,
 * the dashboard is an empty landing page after sign-in.
 */
final class LockedDashboard extends BaseExtension
{
    /**
     * @param  array<class-string>  $widgets
     * @return array<class-string>
     */
    public function getWidgets(array $widgets): array
    {
        return [];
    }
}
