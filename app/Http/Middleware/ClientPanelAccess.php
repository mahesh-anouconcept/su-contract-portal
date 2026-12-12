<?php

namespace App\Http\Middleware;

use App\Auth\ActingOnBehalf;
use App\Auth\ClientMembership;
use App\Auth\PanelAccess;
use App\Auth\SessionLimits;
use App\Branding\ClientTheme;
use App\Models\User;
use App\Support\ContractContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every signed-in client panel request, Livewire updates included, before any record
 * loads: ends sessions signed in under an older session version or past the idle or absolute limit (SessionLimits), refuses people without an
 * active membership in an open contract, and sets the contract context from the membership.
 */
final class ClientPanelAccess
{
    /** Session key holding the person's session version at sign-in, set on the Login event. */
    public const SESSION_VERSION = 'client_session_version';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (ActingOnBehalf::inSession()) {
            $response = $this->actingChecks($request);

            if ($response !== null) {
                return $response;
            }

            $user = Auth::guard('web')->user();
        }

        if ($user instanceof User
            && ((int) $request->session()->get(self::SESSION_VERSION, 0) !== (int) $user->getAttribute('session_version') || SessionLimits::expired($request))) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort_if($request->hasHeader('X-Livewire'), 403);

            return redirect()->guest((string) Filament::getPanel(PanelAccess::CLIENT_PANEL)->getLoginUrl());
        }

        $contract = ClientMembership::openContractOf($user);
        abort_if($contract === null, 403);

        $context = app(ContractContext::class);
        $context->set($contract);
        app(ClientTheme::class)->apply($contract);

        // A Livewire update runs this middleware first, as a "persistent middleware", and the component
        // runs only after it returns. Clearing the context here would leave the component without one,
        // so for a Livewire update the context is cleared when the request ends instead.
        if ($request->hasHeader('X-Livewire')) {
            app()->terminating(fn () => $context->clear());

            return $next($request);
        }

        try {
            return $next($request);
        } finally {
            $context->clear();
        }
    }

    /**
     * While acting: the session is checked again on every request (limit, permission, contract
     * access, staff sign-out). An ended session sends the staff member back to the person's record.
     * Sign-in, password, authenticator and set-up pages are refused; signing out ends the session.
     */
    private function actingChecks(Request $request): ?Response
    {
        $acting = app(ActingOnBehalf::class);
        $session = $acting->current();

        if ($session === null) {
            abort_if($request->hasHeader('X-Livewire'), 403);
            $ended = $acting->endedHere();

            return redirect()->to($ended === null ? (string) Filament::getPanel(PanelAccess::STAFF_PANEL)->getUrl() : ActingOnBehalf::returnUrl($ended));
        }

        // The staff member's own idle or 12-hour limit. The person is never signed out or touched
        // here (their remember token and security log are not ours to change): the acting session
        // ends, the whole browser session is dropped and the staff member signs in again.
        if (SessionLimits::expired($request)) {
            $acting->end($session, 'expired');
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort_if($request->hasHeader('X-Livewire'), 403);

            return redirect()->guest((string) Filament::getPanel(PanelAccess::STAFF_PANEL)->getLoginUrl());
        }

        if ($request->routeIs('filament.portal.auth.logout')) {
            $acting->end($session, 'staff_ended');

            return redirect()->to(ActingOnBehalf::returnUrl($session));
        }

        if ($request->routeIs('filament.portal.auth.*')) {
            ActingOnBehalf::recordBlocked('Opened a sign-in, password or authenticator page');
            abort(403, 'This page is not available while you act on behalf of someone.');
        }

        return null;
    }
}
