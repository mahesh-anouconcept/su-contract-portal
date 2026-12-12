<?php

namespace App\Http\Middleware;

use App\Auth\ActingOnBehalf;
use App\Auth\TermsAcceptance;
use App\Filament\Client\Pages\AcceptTerms;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in client person who hasn't accepted the current terms and privacy notice is sent to
 * the page that asks them, before any other page. The terms page, the privacy notice and sign-out
 * stay open. Checkout also refuses an unaccepted person on the server (Livewire calls skip this
 * redirect, so the money step does not rely on it).
 */
final class RequireTermsAccepted
{
    public function __construct(private readonly TermsAcceptance $terms) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        // Staff acting for a person cannot accept for them; the money step still refuses an unaccepted person.
        if (! $user instanceof User || ActingOnBehalf::active() || $this->terms->hasAccepted($user) || $request->hasHeader('X-Livewire') || ! $request->isMethodSafe()
            || $request->routeIs(['filament.portal.pages.terms', 'filament.portal.pages.privacy', 'filament.portal.auth.*'])) {
            return $next($request);
        }

        return redirect()->to(AcceptTerms::getUrl());
    }
}
