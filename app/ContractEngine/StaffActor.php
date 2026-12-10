<?php

namespace App\ContractEngine;

use App\Auth\PanelAccess;
use App\Auth\StaffRoles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;

/** The signed-in staff member, re-read, active with MFA and holding the permission; otherwise refused. */
final class StaffActor
{
    public static function require(Staff $by, string $permission): Staff
    {
        $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveStaffWithMfa($fresh) || ! $fresh->can($permission)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $fresh;
    }
}
