<?php

namespace App\Http\Controllers;

use App\Emails\EmailLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Opens the page an email link points to. The portal's own pages are not signed (the person's normal
 * navigation would break), so the signature and the 30-day expiry are enforced here. The page itself
 * still needs a normal sign-in; a bad or expired link opens nothing and sends the person to sign in.
 */
class EmailLinkController extends Controller
{
    public function __invoke(Request $request, string $page): RedirectResponse
    {
        if (! $request->hasValidSignature() || ! array_key_exists($page, EmailLink::PAGES)) {
            return redirect()->route('filament.portal.auth.login')
                ->with('status', 'That link has expired. Please sign in as usual.');
        }

        return redirect()->route(EmailLink::PAGES[$page]);
    }
}
