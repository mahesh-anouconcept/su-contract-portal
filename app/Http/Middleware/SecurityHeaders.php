<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Vite;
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
        $nonce = Vite::useCspNonce();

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
     * The framework's own inline scripts that Filament renders without a nonce, each matched by how its body begins (the
     * embedded data can vary). Only these get the nonce. Any other inline script stays without one, so the policy can block it.
     */
    public const FRAMEWORK_SCRIPTS = [
        '/^const loadDarkMode = \(\) => \{/',
        '/^loadDarkMode\(\)$/',
        "/^if \(! window\.Alpine\?\.store\('sidebar'\)\) \{/",
        '/^window\.filamentData = /',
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

                foreach (self::FRAMEWORK_SCRIPTS as $known) {
                    if (preg_match($known, $body) === 1) {
                        return '<script nonce="'.$nonce.'"'.$match[1].'>'.$match[2].'</script>';
                    }
                }

                return $match[0];
            },
            $html,
        ) ?? $html);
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
