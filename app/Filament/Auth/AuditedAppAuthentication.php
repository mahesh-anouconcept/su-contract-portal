<?php

namespace App\Filament\Auth;

use App\Audit\StaffAudit;
use App\Auth\SuperAdminFloor;
use App\Http\Middleware\ClientPanelAccess;
use App\Lunar\Http\StaffPanelAccess;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use SensitiveParameter;

/**
 * Filament's app MFA, with every staff credential write audited in the same transaction as the
 * write: enrolling or removing the app, replacing recovery codes, and using a recovery code.
 * Client users are audited by their own model (secrets excluded), so no second row is written.
 */
class AuditedAppAuthentication extends AppAuthentication
{
    public function saveSecret(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret): void
    {
        DB::transaction(function () use ($user, $secret): void {
            if ($user instanceof Staff) {
                SuperAdminFloor::lock(); // enrolling or removing MFA changes who counts as an active super admin
            }

            parent::saveSecret($user, $secret);

            if ($user instanceof Staff) {
                StaffAudit::record($user, $secret === null ? 'app_authentication_disabled' : 'app_authentication_enabled', $user);
                $this->endOtherSessions($user, 'staff', StaffPanelAccess::SESSION_VERSION);
            }

            if ($user instanceof User) {
                $this->endOtherSessions($user, 'web', ClientPanelAccess::SESSION_VERSION);
            }
        });
    }

    /**
     * Enrolling or removing the app changes what a password alone can reach, so every other session
     * of this person ends (session version advanced, StaffPanelAccess); the session that made the
     * change, if it is theirs, keeps going with the new version. Staff and client people alike
     * (StaffPanelAccess, ClientPanelAccess).
     */
    private function endOtherSessions(Staff|User $person, string $guard, string $sessionKey): void
    {
        // Read under a row lock (staff: after the staff-access lock held by saveSecret): the model may
        // predate a deactivation that advanced the version while this request waited, and that
        // sign-out must stand.
        $stored = (int) $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->value('session_version');
        $version = $stored + 1;
        $person->forceFill(['session_version' => $version])->save();

        // This session keeps going only if it was still current; a session already ended stays ended.
        if (Auth::guard($guard)->id() === $person->getKey()
            && (int) session()->get($sessionKey, 0) === $stored) {
            session()->put($sessionKey, $version);
        }
    }

    /**
     * @param  array<string> | null  $codes
     */
    public function saveRecoveryCodes(HasAppAuthenticationRecovery $user, #[SensitiveParameter] ?array $codes): void
    {
        DB::transaction(function () use ($user, $codes): void {
            parent::saveRecoveryCodes($user, $codes);

            if ($user instanceof Staff) {
                StaffAudit::record($user, 'recovery_codes_replaced', $user);
            }
        });
    }

    public function verifyRecoveryCode(#[SensitiveParameter] string $recoveryCode, ?HasAppAuthenticationRecovery $user = null): bool
    {
        $user ??= Filament::auth()->user();

        return DB::transaction(function () use ($recoveryCode, $user): bool {
            $isValid = parent::verifyRecoveryCode($recoveryCode, $user);

            if ($isValid && $user instanceof Staff) {
                StaffAudit::record($user, 'recovery_code_used', $user);
            }

            return $isValid;
        });
    }
}
