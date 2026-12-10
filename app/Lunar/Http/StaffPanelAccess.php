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
 * - Runs before the panel's access gate. A session whose stored session version differs from the
 *   person's current one (deactivation advances it) is signed out, even while they are deactivated.
 * - Only active staff holding a role on the `staff` guard get past it (Lunar lets any staff in).
 * - Until MFA is enrolled, only the MFA setup page and sign-out are reachable.
 * - With MFA, only the (empty) dashboard, the staff, role, allowance, catalogue and recycle bin screens (products with their variant and image tabs, and the contract catalogue), the contracts list and
 *   contract builder (task 8), the contract versions, delivery addresses and people's addresses pages (tasks 12C, 12D),
 *   the order approvals page (task 12B), contract branding (task 7) and the panel's own auth
 *   routes are reachable; each screen then checks its policy. Every Lunar resource stays
 *   locked until a later task audits its writes and adds it here.
 */
final class StaffPanelAccess
{
    /** Session key holding the person's session version at sign-in, set on the Login event. */
    public const SESSION_VERSION = 'staff_session_version';

    /** Route names (after the `filament.lunar.` prefix) reachable before MFA is enrolled. */
    private const BEFORE_MFA = ['auth.multi-factor-authentication.set-up-required', 'auth.logout'];

    /** Route names reachable with MFA. */
    private const WITH_MFA = [
        'pages.dashboard',
        'resources.staff.index',
        'resources.roles.index',
        'resources.roles.create',
        'resources.roles.edit',
        'pages.contracts',
        'pages.contract-builder',
        'pages.contract-versions',
        'pages.delivery-addresses',
        // Task 12A: each allowance page checks its own permission (canAccess).
        'pages.allowances.setup',
        'pages.allowances.people',
        'pages.allowances.requests',
        'pages.people-addresses',
        'pages.contract-branding',
        // Task 12B: checks Approve:Order itself (canAccess).
        'pages.order-approvals',
        // Task 21: checks the super admin role itself (canAccess).
        'pages.integrations',
        // Task 17: checks View:ContractEmailsPage itself (canAccess).
        'pages.contract-emails',
        'resources.catalogue-products.index',
        'resources.catalogue-products.create',
        'resources.catalogue-products.edit',
        'pages.contract-catalogue',
        'pages.recycle-bin',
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

    /**
     * Was this session signed in under an older session version? The version stored at sign-in
     * comes from the same row read that signed the person in, so a sign-in racing a deactivation
     * holds the old version and is refused once the deactivation commits. A session with no
     * stored version counts as version 0, the version every account starts with.
     */
    private function sessionRevoked(Request $request, mixed $staff): bool
    {
        return $staff !== null
            && (int) $request->session()->get(self::SESSION_VERSION, 0) !== (int) $staff->getAttribute('session_version');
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
