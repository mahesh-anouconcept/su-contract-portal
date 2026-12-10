<?php

declare(strict_types=1);

namespace App\Policies;

use App\Auth\PanelAccess;
use App\Lunar\Models\ProductVariant;
use Illuminate\Foundation\Auth\User as AuthUser;

/** The variants tab of the staff product screen. "Delete" means archive. */
class ProductVariantPolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('ViewAny:ProductVariant');
    }

    public function view(AuthUser $authUser, ProductVariant $variant): bool
    {
        return $this->viewAny($authUser);
    }

    public function create(AuthUser $authUser): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Create:ProductVariant');
    }

    public function update(AuthUser $authUser, ProductVariant $variant): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Update:ProductVariant');
    }

    public function delete(AuthUser $authUser, ProductVariant $variant): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Delete:ProductVariant');
    }
}
