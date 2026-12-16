<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Vite;
use JsonException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Security headers on every response (ASVS 14.4, 14.5, 9.1.1).
 *
 * Enforced now: frame-ancestors (no framing), nosniff, Referrer-Policy, Permissions-Policy, HSTS
 * (production only) and no-store on signed-in pages. The content policy is Report-Only until its
 * enforcement date (TASKS.md), because Filament, Livewire and Alpine still render inline code
 * that needs a nonce review. Violations go to CspReportController.
 */
final class SecurityHeaders
{
    public const REPORT_PATH = '/csp-report';

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::cspNonce() ?? Vite::useCspNonce();

        $response = $next($request);
        $this->nonceInlineScripts($response, $nonce);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', self::withFrameAncestors((string) $response->headers->get('Content-Security-Policy')));
        $response->headers->set('Content-Security-Policy-Report-Only', self::policy($nonce));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), usb=(), interest-cohort=()');

        if (app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if ($this->isSignedIn($request) && ! $response->headers->hasCacheControlDirective('max-age') && ! $response->headers->hasCacheControlDirective('no-store')) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }

    /**
     * The framework's own static inline scripts that Filament renders without a nonce, matched EXACTLY: the SHA-256 of the whole
     * body after trimming outer whitespace. Only these (and the data script below) get the nonce. Any other inline script stays
     * without one, so the policy can block it.
     */
    public const FRAMEWORK_SCRIPT_HASHES = [
        '64817bda9a1dc39e609baa9be51fd4a1ee26da833c56e6d79612cb1ba48f18da', // if (! window.Alpine?
        '684bc1f5ecdbfbdfdba18f96d7bab6d92662ce7779b055b2f7acc6862d0aa7ae', // loadDarkMode()
        'a98eba545f291ada5e93ff060335a08d6974ece670874e50b49d1d7f3c7733f7', // const loadDarkMode =
    ];

    /** Adds this response's nonce to the known framework inline scripts only, never to a script that is not on the list. */
    private function nonceInlineScripts(Response $response, string $nonce): void
    {
        $type = (string) $response->headers->get('Content-Type');

        if ($nonce === '' || ! str_contains($type, 'text/html') || $response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return;
        }

        $html = $response->getContent();

        if (! is_string($html) || ! str_contains($html, '<script')) {
            return;
        }

        $response->setContent(preg_replace_callback(
            '/<script\b([^>]*)>(.*?)<\/script>/is',
            function (array $match) use ($nonce): string {
                $body = trim($match[2]);

                if ($body === '' || preg_match('/\b(?:nonce|src)=/i', $match[1]) === 1) {
                    return $match[0];
                }

                if (self::isFrameworkScript($body)) {
                    return '<script nonce="'.$nonce.'"'.$match[1].'>'.$match[2].'</script>';
                }

                return $match[0];
            },
            $html,
        ) ?? $html);
    }

    /** True for a known static framework script (exact hash), or Filament's page-data script when what follows the assignment is only JSON. */
    public static function isFrameworkScript(string $body): bool
    {
        $body = trim($body);

        foreach (self::FRAMEWORK_SCRIPT_HASHES as $hash) {
            if (hash_equals($hash, hash('sha256', $body))) {
                return true;
            }
        }

        $prefix = 'window.filamentData = ';

        if (! str_starts_with($body, $prefix)) {
            return false;
        }

        try {
            json_decode(rtrim(trim(substr($body, strlen($prefix))), ';'), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return true;
    }

    /** The Vite dev server's origin, only on a local machine while its hot file exists (never in production). */
    private static function devOrigin(): ?string
    {
        if (! app()->isLocal() || ! is_file(public_path('hot'))) {
            return null;
        }

        $origin = trim((string) file_get_contents(public_path('hot')));

        return preg_match('#^https?://[\w.\-\[\]:]+$#', $origin) === 1 ? rtrim($origin, '/') : null;
    }

    /** The content policy. Alpine needs 'unsafe-eval'; Stripe needs its own script, frame and connection hosts. */
    public static function policy(string $nonce): string
    {
        $dev = self::devOrigin();
        $socket = $dev === null ? '' : ' '.preg_replace('#^http#', 'ws', $dev);
        $dev = $dev === null ? '' : ' '.$dev;

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval' https://js.stripe.com https://*.js.stripe.com{$dev}",
            "style-src 'self' 'unsafe-inline'{$dev}",
            "img-src 'self' data: blob: https:",
            "font-src 'self' data:{$dev}",
            "connect-src 'self' https://api.stripe.com{$dev}{$socket}",
            'frame-src https://js.stripe.com https://*.js.stripe.com https://hooks.stripe.com',
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            'report-uri '.self::REPORT_PATH,
        ]);
    }

    /** Keeps a policy the route already set (for example the logo's sandbox) and adds frame-ancestors only when it has none. */
    private static function withFrameAncestors(string $existing): string
    {
        if (trim($existing) === '') {
            return "frame-ancestors 'none'";
        }

        if (preg_match('/(^|;)\s*frame-ancestors\b/i', $existing) === 1) {
            return $existing;
        }

        return rtrim(trim($existing), ';')."; frame-ancestors 'none'";
    }

    private function isSignedIn(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        return Auth::guard('web')->check() || Auth::guard('staff')->check();
    }
}
