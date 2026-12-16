<?php

use App\Http\Controllers\BrandedSignInController;
use App\Http\Controllers\BrandLogoController;
use App\Http\Controllers\ClientInvitationController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\EmailLinkController;
use App\Http\Controllers\ShipStationWebhookController;
use App\Http\Controllers\StaffInvitationController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\UnknownAddressController;
use App\Http\Middleware\ClientPanelAccess;
use App\Http\Middleware\UsePanelGuard;
use Illuminate\Support\Facades\Route;

// The client portal (Filament, panel path '') serves the site root; staff use /admin.

// Staff invitation links (guests). The controller checks each signature itself, so a tampered
// link gets the same "not valid" page as any other bad link. `panel:lunar` gives the pages the
// staff panel's brand; UsePanelGuard makes the staff guard the audit actor's guard (a guest: none).
Route::controller(StaffInvitationController::class)
    ->prefix('admin/invitation/{token}')
    ->middleware(['panel:lunar', UsePanelGuard::class, 'throttle:20,1'])
    ->name('staff-invitation.')
    ->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'accept')->name('accept');
        Route::post('/resend', 'resend')->name('resend');
    });

// Client invitation links (guests), in the client portal's brand. The signature covers the
// contract and the token; the controller checks it and runs the request inside that contract.
Route::controller(ClientInvitationController::class)
    ->prefix('invitation/{contract}/{token}')
    ->whereNumber('contract')
    ->middleware(['panel:portal', UsePanelGuard::class, 'throttle:20,1'])
    ->name('client-invitation.')
    ->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'accept')->name('accept');
        Route::post('/resend', 'resend')->name('resend');
    });

// Links in emails to the portal's pages: signed and expiring; the controller checks the signature
// and, when it fails, sends the person to the normal sign-in. No contract context is needed here.
Route::get('email-link/{page}', EmailLinkController::class)
    ->middleware(['web', 'throttle:60,1'])
    ->name('email-link');

// Stripe's webhook: CSRF-exempt (see bootstrap/app.php); the controller verifies the signature
// over the raw body. Register this URL with Stripe for payment_intent.succeeded,
// payment_intent.payment_failed, payment_intent.canceled, charge.refunded, refund.updated and refund.failed.
Route::post('stripe/webhook', StripeWebhookController::class)->middleware('throttle:120,1')->name('stripe.webhook');

// Browsers post content-policy violation reports here (Report-Only mode). Rate- and size-limited; see CspReportController.
Route::post('csp-report', CspReportController::class)->middleware('throttle:20,1')->name('csp-report');

// ShipStation's webhook: CSRF-exempt (see bootstrap/app.php). The throttle runs before the controller
// checks the secret token in the address. The body is never read: the webhook only asks for a poll.
Route::post('shipstation/webhook/{token}', ShipStationWebhookController::class)
    ->middleware('throttle:30,1')
    ->name('shipstation.webhook');

// The signed-in person's own contract logo (task 7). ClientPanelAccess checks the session and
// membership and sets the contract context; there is no contract in the address.
Route::get('/brand/logo', BrandLogoController::class)
    ->middleware(['web', 'auth:web', ClientPanelAccess::class])
    ->name('brand.logo');

// A contract's branded sign-in address and logo (task 7B): signed, and keyed by the contract's
// rotatable entry key. Guests only read the brand; neither route sets the contract context.
Route::controller(BrandedSignInController::class)
    ->prefix('c/{entryKey}')
    ->middleware(['web', 'throttle:60,1'])
    ->group(function (): void {
        Route::get('/login', 'show')->name('brand.signin');
        Route::get('/logo', 'logo')->name('brand.signin-logo');
    });

// An address that matches no route: signed-out visitors get the sign-in page, exactly as for a real
// page, so they cannot learn which addresses exist (OWASP WSTG-INFO-04). Signed-in people get a 404.
Route::fallback(UnknownAddressController::class)->middleware(['web', 'throttle:60,1']);
