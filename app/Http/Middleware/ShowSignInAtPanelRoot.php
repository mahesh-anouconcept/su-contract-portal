<?php

namespace App\Http\Middleware;

use App\Auth\PanelAccess;
use App\Filament\Auth\Login;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signed out, a visit to `/admin` shows Filament's own sign-in page right there, with the address
 * unchanged (no redirect to /admin/login). Signed in, the request carries on to the dashboard.
 * Runs with the panel's page middleware, before the sign-in check, so the dashboard route's access
 * gates are never skipped for a signed-in person: only a request with no staff session is answered
 * here, and only by the sign-in page, which holds no data.
 */
final class ShowSignInAtPanelRoot
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if (! $request->isMethod('GET')
            || ! $route instanceof Route
            || $route->getName() !== 'filament.'.PanelAccess::STAFF_PANEL.'.pages.dashboard'
            || Filament::auth()->check()) {
            return $next($request);
        }

        if (! Filament::getPanel(PanelAccess::STAFF_PANEL)->hasLogin()) {
            return $next($request);
        }

        // Serve the sign-in page for this very request, so the address stays /admin.
        $login = new Route(['GET'], $route->uri(), [Login::class, '__invoke']);
        $login->setRouter(app('router'))->setContainer(app());
        $login->bind($request);
        $request->setRouteResolver(static fn (): Route => $login);

        return $login->run();
    }
}
