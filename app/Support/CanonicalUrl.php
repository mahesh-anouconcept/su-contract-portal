<?php

namespace App\Support;

use Illuminate\Support\Facades\URL;

/**
 * Every generated link uses the host in APP_URL, whatever Host header the request carried
 * (ASVS 5.1.5, Host-header poisoning of reset and invitation links). There is one canonical host:
 * contract sign-in pages are paths (/c/{entryKey}), not domains. Proxies are not trusted.
 */
final class CanonicalUrl
{
    public static function apply(): void
    {
        URL::forceRootUrl((string) config('app.url'));

        // Behind cPanel's proxy a request can look like plain http: links are still https (ASVS 9.1.1).
        if (! app()->environment(['local', 'testing'])) {
            URL::forceScheme('https');
        }
    }
}
