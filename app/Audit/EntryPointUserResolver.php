<?php

namespace App\Audit;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use OwenIt\Auditing\Contracts\UserResolver;

/**
 * The audit actor is the person signed in on the guard the current entry point uses (a panel's
 * Authenticate middleware selects its guard), never whichever guard happens to hold a session.
 * A browser can be signed in as client and staff at once; each side's writes name its own actor.
 */
final class EntryPointUserResolver implements UserResolver
{
    public static function resolve(): ?Authenticatable
    {
        return Auth::guard()->user();
    }
}
