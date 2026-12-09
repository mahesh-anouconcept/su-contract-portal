<?php

namespace App\Lunar\Http;

use App\Auth\PanelAccess;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every authenticated staff panel request, Livewire updates included (persistent).
 * - A session started before the person's `sessions_revoked_at` (set on deactivation) is signed out.
 * - Only active staff holding a role on the `staff` guard get past it (Lunar lets any staff in).
 * - Until MFA is enrolled, only the MFA setup page and sign-out are reachable.
 * - With MFA, only the (empty) dashboard, the staff and role screens and the panel's own auth
 *   routes are reachable; each screen then checks its policy. Every Lunar resource stays
 *   locked until a later task audits its writes and adds it here.
 */
final class StaffPanelAccess
{
    /** Session key holding when the staff member signed in (Unix seconds), set on the Login event. */
    public const SIGNED_IN_AT = 'staff_signed_in_at';

    /** Route names (after the `filament.lunar.` prefix) reachable before MFA is enrolled. */
    private const BEFORE_MFA = ['auth.multi-factor-authentication.set-up-required', 'auth.logout'];

    /** Route names reachable with MFA. */
    private const WITH_MFA = [
        'pages.dashboard',
        'resources.staff.index',
        'resources.roles.index',
        'resources.roles.create',
        'resources.roles.edit',
        ...self::BEFORE_MFA,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $staff = Auth::guard('staff')->user();

        if ($this->sessionRevoked($request, $staff)) {
            Auth::guard('staff')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort_if($request->hasHeader('X-Livewire'), 403);

            return redirect()->guest((string) Filament::getPanel(PanelAccess::STAFF_PANEL)->getLoginUrl());
        }

        abort_unless(PanelAccess::isActiveStaff($staff), 403);

        $routeName = (string) $request->route()?->getName();
        $prefix = 'filament.'.PanelAccess::STAFF_PANEL.'.';

        if (! PanelAccess::isActiveStaffWithMfa($staff)) {
            if (in_array($routeName, $this->named($prefix, self::BEFORE_MFA), true)) {
                return $next($request);
            }

            abort_if($request->hasHeader('X-Livewire'), 403);

            return redirect()->guest((string) Filament::getPanel(PanelAccess::STAFF_PANEL)->getSetUpRequiredMultiFactorAuthenticationUrl());
        }

        abort_unless(in_array($routeName, $this->named($prefix, self::WITH_MFA), true), 403);

        return $next($request);
    }

    /** Did this session start before the person's sessions were revoked? */
    private function sessionRevoked(Request $request, mixed $staff): bool
    {
        $revokedAt = $staff?->getAttribute('sessions_revoked_at');

        if ($revokedAt === null) {
            return false;
        }

        $startedAt = $request->session()->get(self::SIGNED_IN_AT);

        return ! is_int($startedAt) || $startedAt <= Carbon::parse($revokedAt)->getTimestamp();
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function named(string $prefix, array $names): array
    {
        return array_map(fn (string $name): string => $prefix.$name, $names);
    }
}
