<?php

declare(strict_types=1);

namespace App\Policies;

use App\Auth\PanelAccess;
use App\Lunar\Models\Media;
use Illuminate\Foundation\Auth\User as AuthUser;

/** The images tab of the staff product screen. "Update" covers changing the order. */
class MediaPolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('ViewAny:ProductImage');
    }

    public function view(AuthUser $authUser, Media $media): bool
    {
        return $this->viewAny($authUser);
    }

    public function create(AuthUser $authUser): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Create:ProductImage');
    }

    public function update(AuthUser $authUser, Media $media): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Update:ProductImage');
    }

    public function delete(AuthUser $authUser, Media $media): bool
    {
        return PanelAccess::isActiveStaffWithMfa($authUser) && $authUser->can('Delete:ProductImage');
    }
}
