<?php

use App\Http\Controllers\StaffInvitationController;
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
