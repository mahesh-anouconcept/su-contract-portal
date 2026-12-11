<?php

use App\Http\Controllers\CspReportController;
use Illuminate\Support\Facades\Log;

function secCspReport(array $body = []): string
{
    return json_encode(['csp-report' => $body + [
        'violated-directive' => 'script-src-elem',
        'blocked-uri' => 'https://evil.test/x.js?token=secret',
        'document-uri' => 'https://portal.test/admin?reset=abc',
    ]], JSON_THROW_ON_ERROR);
}

it('accepts a report without a CSRF token or session, answers 204 and logs it without query strings', function () {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], secCspReport())->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Content policy violation'
        && $context['blocked'] === 'https://evil.test/x.js'
        && $context['page'] === 'https://portal.test/admin'
        && ! str_contains(json_encode($context), 'secret'));
});

it('refuses a body over 8 KB', function () {
    Log::spy();
    $big = secCspReport(['original-policy' => str_repeat('a', CspReportController::MAX_BYTES)]);

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $big)->assertStatus(413);

    Log::shouldNotHaveReceived('warning');
});

it('ignores a body that is not a report', function () {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], [], 'not json')->assertNoContent();

    Log::shouldNotHaveReceived('warning');
});

it('rate-limits reports to 20 a minute', function () {
    foreach (range(1, 20) as $ignored) {
        $this->call('POST', '/csp-report', [], [], [], [], secCspReport())->assertNoContent();
    }

    $this->call('POST', '/csp-report', [], [], [], [], secCspReport())->assertStatus(429);
});

it('rate-limits the Stripe webhook to 120 a minute', function () {
    $route = app('router')->getRoutes()->getByName('stripe.webhook');

    expect($route->gatherMiddleware())->toContain('throttle:120,1');
});
