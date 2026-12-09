<?php

use App\Http\Controllers\StaffInvitationController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Staff invitation links (guests). The controller checks each signature itself, so a tampered
// link gets the same "not valid" page as any other bad link.
Route::controller(StaffInvitationController::class)
    ->prefix('staff/invitation/{token}')
    ->middleware('throttle:20,1')
    ->name('staff-invitation.')
    ->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'accept')->name('accept');
        Route::post('/resend', 'resend')->name('resend');
    });
