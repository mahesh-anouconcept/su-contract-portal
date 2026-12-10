<?php

namespace App\Allowances;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;

/**
 * The first step of every Southern Uniforms allowance action (lock order step 1): the staff
 * member must be the one signed in on the staff guard, and is re-read from the database: active,
 * with MFA, holding the permission now, and (when a contract is set) allowed to see that contract. It
 * does not take 4A's staff-access lock (plan revision 1).
 */
final class StaffActor
{
    public const SET_UP = 'Update:Contract';

    public const ADJUST = 'Adjust:Allowance';

    public static function assert(Staff $by, string $permission): Staff
    {
        $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveStaffWithMfa($fresh) || ! app(StaffRoles::class)->permissionsOf($fresh)->contains($permission)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        // Task 11A: inside a contract, the staff member must be one who may see it.
        $context = app(ContractContext::class);
        if ($context->has() && ! StaffContracts::allows($fresh, $context->id())) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $fresh;
    }

    /** For screens: may the signed-in staff member use this permission? */
    public static function allows(mixed $user, string $permission): bool
    {
        return $user instanceof Staff && PanelAccess::isActiveStaffWithMfa($user) && $user->can($permission);
    }
}
