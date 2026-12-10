<?php

namespace App\Filament\Staff\Pages;

use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Lunar\Admin\Models\Staff;

/** The signed-in staff member, passed to the allowance actions, which check them again. */
trait StaffAllowanceActor
{
    private static function actor(): Staff
    {
        $staff = Filament::auth()->user();

        return $staff instanceof Staff ? $staff : throw new AuthorizationException('You don’t have permission to do that.');
    }
}
