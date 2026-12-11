<?php

namespace App\Auth;

use Illuminate\Http\Request;

/**
 * How long a sign-in lasts (ASVS 3.3.1, 3.3.2): 30 minutes without activity (SESSION_LIFETIME) and
 * 12 hours in all (SESSION_ABSOLUTE_LIFETIME), on both panels. The sign-in stamps the session; both
 * panel middlewares ask expired() on every request, Livewire updates included, and each request
 * refreshes the idle clock. A session with no stamp (signed in before this existed) is stamped on its
 * next request, so it gets the full limits from then on.
 */
final class SessionLimits
{
    private const STARTED = 'session_started_at';

    private const LAST_SEEN = 'session_last_seen_at';

    /** Called when someone signs in. */
    public static function start(): void
    {
        session()->put([self::STARTED => now()->getTimestamp(), self::LAST_SEEN => now()->getTimestamp()]);
    }

    /** True when the session is past either limit. Otherwise it counts as activity. */
    public static function expired(Request $request): bool
    {
        $session = $request->session();
        $now = now()->getTimestamp();

        $started = (int) $session->get(self::STARTED, $now);
        $lastSeen = (int) $session->get(self::LAST_SEEN, $now);

        if ($now - $started > (int) config('session.absolute_lifetime') * 60
            || $now - $lastSeen > (int) config('session.lifetime') * 60) {
            return true;
        }

        $session->put([self::STARTED => $started, self::LAST_SEEN => $now]);

        return false;
    }
}
