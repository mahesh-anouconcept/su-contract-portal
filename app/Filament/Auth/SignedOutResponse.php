<?php

namespace App\Filament\Auth;

use Filament\Auth\Http\Responses\Contracts\LogoutResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/** After sign-out, both panels show the "You were signed out" page (Figma 27:175) instead of the sign-in form. */
class SignedOutResponse implements LogoutResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        return redirect()->to(route(Filament::getCurrentOrDefaultPanel()->generateRouteName('auth.signed-out')));
    }
}
