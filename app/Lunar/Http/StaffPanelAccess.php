<?php

namespace App\Lunar\Http;

use App\Auth\PanelAccess;
use App\Auth\SessionLimits;
use App\Support\FeatureManifests;
use Closure;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every authenticated staff panel request, Livewire updates included (persistent).
 * - Runs before the panel's access gate. A session whose stored session version differs from the
 *   person's current one (deactivation advances it) is signed out, even while they are deactivated. So is a session past
 *   the idle or absolute limit (SessionLimits).
 * - Only active staff holding a role on the `staff` guard get past it (Lunar lets any staff in).
 * - Until MFA is enrolled, only the MFA setup page and sign-out are reachable.
 * - With MFA, only the (empty) dashboard, the screens that features declare in their manifest
 *   (app/Features/*.php, key `staff`) and the panel's own auth routes are reachable; each screen
 *   then checks its policy. Every Lunar resource stays locked until a feature audits its writes
 *   and declares it.
 * - A declared route must also be served by the class that declares it: the route's action class
 *   equals the declaring page, or is one of the declaring resource's pages (getPages()). A manifest
 *   that names a Lunar route under one of our pages is refused with 403. The central routes
 *   (dashboard, pre-MFA) are not declared by a manifest and skip this check.
 */
final class StaffPanelAccess
{
    /** Session key holding the person's session version at sign-in, set on the Login event. */
    public const SESSION_VERSION = 'staff_session_version';

    /** Route names (after the `filament.lunar.` prefix) reachable before MFA is enrolled. */
    private const BEFORE_MFA = ['auth.multi-factor-authentication.set-up-required', 'auth.logout'];

    /** The dashboard stays here: it is Lunar's own page, not a feature's. */
    private const DASHBOARD = 'pages.dashboard';

    public function __construct(private readonly FeatureManifests $features) {}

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

        abort_unless(in_array($routeName, $this->named($prefix, $this->routesWithMfa()), true), 403);
        abort_unless($this->servedByDeclaringClass($request, $prefix, $routeName), 403);

        return $next($request);
    }

    /**
     * Was this session signed in under an older session version? The version stored at sign-in
     * comes from the same row read that signed the person in, so a sign-in racing a deactivation
     * holds the old version and is refused once the deactivation commits. A session with no
     * stored version counts as version 0, the version every account starts with.
     */
    private function sessionRevoked(Request $request, mixed $staff): bool
    {
        return $staff !== null
            && ((int) $request->session()->get(self::SESSION_VERSION, 0) !== (int) $staff->getAttribute('session_version')
                || SessionLimits::expired($request));
    }

    /** Does the class serving this route belong to the page or resource that declares the route? */
    private function servedByDeclaringClass(Request $request, string $prefix, string $routeName): bool
    {
        $owner = $this->features->staffRouteOwners()[substr($routeName, strlen($prefix))] ?? null;

        if ($owner === null) {
            return true;
        }

        $served = (string) $request->route()?->getActionName();

        if ($served === $owner) {
            return true;
        }

        if (! is_subclass_of($owner, Resource::class)) {
            return false;
        }

        foreach ($owner::getPages() as $registration) {
            if ($registration->getPage() === $served) {
                return true;
            }
        }

        return false;
    }

    /**
     * The dashboard, the routes each feature's manifest declares, and the pre-MFA routes. A route
     * that no manifest declares is refused, so every Lunar resource stays locked.
     *
     * @return list<string>
     */
    private function routesWithMfa(): array
    {
        return [self::DASHBOARD, ...$this->features->staffRoutes(), ...self::BEFORE_MFA];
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
