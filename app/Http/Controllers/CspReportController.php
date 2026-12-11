<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Receives content-policy violation reports from browsers (Report-Only mode). Open to anyone, so it
 * is rate-limited by its route, refuses bodies over 8 KB, and logs only short strings with the query
 * string removed. It stores nothing else and always answers without a body.
 */
final class CspReportController extends Controller
{
    public const MAX_BYTES = 8192;

    public function __invoke(Request $request): Response
    {
        if ((int) $request->header('Content-Length', '0') > self::MAX_BYTES) {
            return response('', 413);
        }

        $body = $request->getContent();

        if (strlen($body) > self::MAX_BYTES) {
            return response('', 413);
        }

        $decoded = json_decode($body, true);
        $report = is_array($decoded) ? ($decoded['csp-report'] ?? $decoded[0]['body'] ?? null) : null;

        if (is_array($report)) {
            Log::warning('Content policy violation', [
                'directive' => $this->short($report['violated-directive'] ?? $report['effectiveDirective'] ?? null),
                'blocked' => $this->short($report['blocked-uri'] ?? $report['blockedURL'] ?? null),
                'page' => $this->short($report['document-uri'] ?? $report['documentURL'] ?? null),
                'policy' => SecurityHeaders::REPORT_PATH,
            ]);
        }

        return response('', 204);
    }

    /** A short string with no query string or fragment (those can hold tokens). */
    private function short(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return mb_substr(preg_replace('/[?#].*$/', '', $value) ?? '', 0, 200);
    }
}
