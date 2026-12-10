<?php

namespace App\Lunar\Staff;

use App\Auth\PanelAccess;
use App\Auth\StaffRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Lunar\Admin\Models\Staff;

/**
 * Shared by the staff catalogue writers: the person signed in on the staff guard is re-read and
 * must be active, hold MFA and hold the named permission, for every call (not only the screens).
 * The staff guard becomes the default one, so audit rows name that person as the actor.
 */
trait ActsAsStaff
{
    private function actor(string $permission): Staff
    {
        $signedIn = Auth::guard(StaffRoles::GUARD)->user();
        $staff = $signedIn instanceof Staff ? Staff::query()->find($signedIn->getKey()) : null;

        if (! $staff instanceof Staff || ! PanelAccess::isActiveStaffWithMfa($staff) || ! $staff->can($permission)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        Auth::shouldUse(StaffRoles::GUARD);

        return $staff;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(array $data, array $rules): array
    {
        return Validator::make($data, $rules)->validate();
    }
}
