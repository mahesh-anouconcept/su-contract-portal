<?php

namespace App\Http\Controllers;

use App\Auth\PanelAccess;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Answers an address that matches no route (OWASP WSTG-INFO-04, route enumeration).
 *
 * - A signed-out visitor gets the same answer as for a real page, the panel's sign-in page, so trying
 *   addresses tells them nothing: /admin/... goes to the staff sign-in, anything else to the client sign-in.
 * - A signed-in person, a JSON request or any other method gets a plain 404.
 */
final class UnknownAddressController
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_if($request->expectsJson(), 404);

        $staffArea = $request->is('admin') || $request->is('admin/*');

        if ($staffArea) {
            abort_if(Auth::guard('staff')->check(), 404);

            return redirect()->guest((string) Filament::getPanel('lunar')->getLoginUrl());
        }

        abort_if(Auth::guard('web')->check() || Auth::guard('staff')->check(), 404);

        return redirect()->guest((string) Filament::getPanel(PanelAccess::CLIENT_PANEL)->getLoginUrl());
    }
}
