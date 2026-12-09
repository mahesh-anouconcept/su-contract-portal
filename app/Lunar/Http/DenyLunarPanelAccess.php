<?php

namespace App\Lunar\Http;

use Closure;
use Illuminate\Http\Request;

final class DenyLunarPanelAccess
{
    public function handle(Request $request, Closure $next): never
    {
        abort(403);
    }
}
