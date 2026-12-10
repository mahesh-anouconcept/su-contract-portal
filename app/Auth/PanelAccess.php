<?php

namespace App\Auth;

use App\Models\Role;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Lunar\Admin\Models\Staff;

/**
 * Who may enter each panel, deny by default. Lunar's Staff::canAccessPanel() allows everyone,
 * so sign-in, password reset, the panel gate and the panel middleware all ask this class instead.
 * Lunar's `admin` column decides nothing: staff need at least one role. Client people need an
 * activated account, an active membership and a live (or ending) contract.
 */
final class PanelAccess
{
    public const STAFF_PANEL = 'lunar';

    public const CLIENT_PANEL = 'portal';

    /** May this person sign in to, or reset a password for, the given panel? */
    public static function allows(Authenticatable $person, Panel $panel): bool
    {
        return match ($panel->getId()) {
            self::STAFF_PANEL => self::isActiveStaff($person),
            self::CLIENT_PANEL => ClientMembership::openContractOf($person) !== null,
            default => false,
        };
    }

    /**
     * Activated, not deactivated, not deleted, and holding at least one staff role.
     * MFA is checked separately so they can enrol.
     */
    public static function isActiveStaff(mixed $person): bool
    {
        return $person instanceof Staff
            && $person->exists
            && ! $person->trashed()
            && $person->getAttribute('activated_at') !== null
            && $person->getAttribute('deactivated_at') === null
            && $person->roles->where('guard_name', Role::GUARD)->isNotEmpty();
    }

    /** Active staff who have also enrolled app MFA: may use the panel and act. */
    public static function isActiveStaffWithMfa(mixed $person): bool
    {
        return self::isActiveStaff($person)
            && $person instanceof HasAppAuthentication
            && filled($person->getAppAuthenticationSecret());
    }

    /** Is the person signed in to the staff panel active staff with MFA, and do they hold this permission? */
    public static function staffCan(string $permission): bool
    {
        $user = Filament::auth()->user();

        return self::isActiveStaffWithMfa($user) && $user->can($permission);
    }

    /** Active staff with MFA who hold the super_admin role. */
    public static function isActiveSuperAdmin(mixed $person): bool
    {
        return self::isActiveStaffWithMfa($person)
            && $person instanceof Staff
            && $person->roles->where('guard_name', Role::GUARD)->contains('name', Role::SUPER_ADMIN);
    }
}
