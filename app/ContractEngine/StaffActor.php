<?php

namespace App\ContractEngine;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;

/** The signed-in staff member, re-read, active with MFA, holding the permission and allowed to see the current contract (if one is set); otherwise refused. */
final class StaffActor
{
    public static function require(Staff $by, string $permission): Staff
    {
        $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveStaffWithMfa($fresh) || ! $fresh->can($permission)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        // Task 11A: inside a contract, the staff member must be one who may see it.
        $context = app(ContractContext::class);
        if ($context->has() && ! StaffContracts::allows($fresh, $context->id())) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $fresh;
    }
}
