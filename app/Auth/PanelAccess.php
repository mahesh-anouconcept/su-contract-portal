<?php

namespace App\Auth;

use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Lunar\Admin\Models\Staff;

/**
 * Who may enter each panel, deny by default. Lunar's Staff::canAccessPanel() allows everyone,
 * so sign-in, password reset, the panel gate and the panel middleware all ask this class instead.
 * Task 4 replaces the "admin" rule with roles; the client panel stays closed until then.
 */
final class PanelAccess
{
    public const STAFF_PANEL = 'lunar';

    public const CLIENT_PANEL = 'portal';

    /** May this person sign in to, or reset a password for, the given panel? */
    public static function allows(Authenticatable $person, Panel $panel): bool
    {
        return match ($panel->getId()) {
            self::STAFF_PANEL => self::isActiveStaffAdmin($person),
            default => false,
        };
    }

    /** An activated, not deleted, staff admin. MFA is checked separately so they can enrol. */
    public static function isActiveStaffAdmin(mixed $person): bool
    {
        return $person instanceof Staff
            && $person->exists
            && ! $person->trashed()
            && $person->admin === true
            && $person->getAttribute('activated_at') !== null;
    }

    /** An active staff admin who has also enrolled app MFA: may use the panel and act. */
    public static function isActiveStaffAdminWithMfa(mixed $person): bool
    {
        return self::isActiveStaffAdmin($person)
            && $person instanceof HasAppAuthentication
            && filled($person->getAppAuthenticationSecret());
    }
}
