<?php

namespace App\Lunar\Http;

use App\Auth\PanelAccess;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every authenticated staff panel request, Livewire updates included (persistent).
 * - Only active staff holding a role on the `staff` guard get past it (Lunar lets any staff in).
 * - Until MFA is enrolled, only the MFA setup page and sign-out are reachable.
 * - With MFA, only the (empty) dashboard, the staff and role screens and the panel's own auth
 *   routes are reachable; each screen then checks its policy. Every Lunar resource stays
 *   locked until a later task audits its writes and adds it here.
 */
final class StaffPanelAccess
{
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

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function named(string $prefix, array $names): array
    {
        return array_map(fn (string $name): string => $prefix.$name, $names);
    }
}
