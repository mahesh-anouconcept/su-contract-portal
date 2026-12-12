<?php

namespace App\Http\Controllers;

use App\Auth\PanelAccess;
use Illuminate\Http\RedirectResponse;

/**
 * `/admin/login` is not an address of its own any more: the staff sign-in page lives at `/admin`.
 * The old address, and any bookmark or redirect that still names it, is sent there for good.
 * The session (and so the "intended" address stored for a deep link) is not touched.
 */
final class SignInAddressRedirectController
{
    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse(route('filament.'.PanelAccess::STAFF_PANEL.'.pages.dashboard'), 301);
    }
}
