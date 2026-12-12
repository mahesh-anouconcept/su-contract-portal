<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

/**
 * The page after sign-out (Figma 27:175), on both panels. It holds no data about the person or any
 * contract: it only says they are signed out and links back to sign-in.
 */
class SignedOutController extends Controller
{
    public function __invoke(): View
    {
        return view('filament.auth.signed-out', ['idleMinutes' => (int) config('session.lifetime')]);
    }
}
