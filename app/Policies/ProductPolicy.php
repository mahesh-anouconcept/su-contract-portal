<?php

declare(strict_types=1);

namespace App\Policies;

use App\Auth\PanelAccess;
use App\Lunar\Models\Product;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Shield-style policy for the staff product screens. "Delete" means archive (soft delete); there
 * is no restore or force-delete here. App\Lunar\Staff\ProductWrites checks the permission again.
 */
class ProductPolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('ViewAny:Product');
    }

    public function view(AuthUser $authUser, Product $product): bool
    {
        return $this->viewAny($authUser);
    }

    public function create(AuthUser $authUser): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Create:Product');
    }

    public function update(AuthUser $authUser, Product $product): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Update:Product');
    }

    public function delete(AuthUser $authUser, Product $product): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Delete:Product');
    }
}
