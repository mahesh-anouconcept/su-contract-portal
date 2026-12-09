<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes the current panel's guard the request's guard before the session is checked, on every
 * panel request (sign-in pages and Livewire updates included). So AuthenticateSession ends a
 * staff session after a staff password change, and audit rows name that guard's person even
 * when the browser is also signed in on the other guard.
 */
final class UsePanelGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::shouldUse(Filament::getCurrentOrDefaultPanel()->getAuthGuard());

        return $next($request);
    }
}
