<?php

use App\Auth\StaffRoles;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Contract;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

afterEach(fn () => SymfonyRequest::setTrustedHosts([]));

it('forbids framing with X-Frame-Options and an enforced frame-ancestors', function () {
    $response = $this->get('/login');

    expect($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'");
});

it('sets nosniff', function () {
    expect($this->get('/login')->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('sets the referrer policy', function () {
    expect($this->get('/login')->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');
});

it('sets a permissions policy that turns off camera, microphone and location', function () {
    $policy = (string) $this->get('/login')->headers->get('Permissions-Policy');

    expect($policy)->toContain('camera=()')->toContain('microphone=()')->toContain('geolocation=()');
});

it('sends the full content policy as Report-Only, with a nonce and the report address', function () {
    $header = (string) $this->get('/login')->headers->get('Content-Security-Policy-Report-Only');

    expect($header)
        ->toContain("default-src 'self'")
        ->toMatch("/script-src 'self' 'nonce-[A-Za-z0-9+\\/=_-]+' 'unsafe-eval' https:\\/\\/js\\.stripe\\.com/")
        ->toContain("style-src 'self' 'unsafe-inline'")
        ->toContain('frame-src https://js.stripe.com https://*.js.stripe.com https://hooks.stripe.com')
        ->toContain('connect-src')->toContain('https://api.stripe.com')
        ->toContain("object-src 'none'")->toContain("base-uri 'self'")->toContain("form-action 'self'")
        ->toContain('report-uri '.SecurityHeaders::REPORT_PATH);
});

it('keeps the content policy Report-Only, never enforced', function () {
    expect((string) $this->get('/login')->headers->get('Content-Security-Policy'))->not->toContain('default-src');
});

it('sends HSTS in production only', function () {
    expect($this->get('/login')->headers->has('Strict-Transport-Security'))->toBeFalse();

    app()->detectEnvironment(fn () => 'production');
    $header = (string) $this->get('/login')->headers->get('Strict-Transport-Security');

    expect($header)->toContain('max-age=31536000');
});

it('sends no-store on signed-in pages', function () {
    signedIn(staffMember());
    $response = $this->get('/admin');

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('sets the headers on a refused request too', function () {
    $response = $this->get('/admin');

    expect($response->headers->get('X-Frame-Options'))->toBe('DENY');
});

it('redirects plain HTTP to HTTPS in .htaccess, and does not use the raw HTTP_HOST variable', function () {
    $rules = (string) file_get_contents(public_path('.htaccess'));

    expect($rules)->toContain('RewriteCond %{HTTPS} !=on')
        ->and($rules)->toContain('RewriteRule ^ https://%{SERVER_NAME}%{REQUEST_URI} [L,R=301]')
        ->and($rules)->not->toContain('%{HTTP_HOST}');
});

it('never skips the HTTPS redirect because of a header the client sends', function () {
    $conditions = collect(explode("\n", (string) file_get_contents(public_path('.htaccess'))))
        ->map(fn (string $line): string => trim($line))
        ->filter(fn (string $line): bool => str_starts_with($line, 'RewriteCond'));

    expect($conditions->filter(fn (string $line): bool => stripos($line, 'X-Forwarded') !== false || stripos($line, '%{HTTP:') !== false && stripos($line, 'Authorization') === false && stripos($line, 'x-xsrf-token') === false)->all())->toBe([])
        ->and($conditions->first())->toBe('RewriteCond %{HTTPS} !=on');
});

it('keeps a policy and cache rule a route already set, and adds frame-ancestors to the policy', function () {
    Route::middleware(['web', SecurityHeaders::class])->get('/__sandboxed', fn () => response('x', 200, [
        'Content-Security-Policy' => "default-src 'none'; sandbox",
        'Cache-Control' => 'private, max-age=300',
    ]));

    $response = $this->get('/__sandboxed');

    expect($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox; frame-ancestors 'none'")
        ->and((string) $response->headers->get('Cache-Control'))->toContain('max-age=300');
});

it('keeps the max-age a route set on a signed-in response instead of forcing no-store', function () {
    Route::middleware(['web', SecurityHeaders::class])->get('/__cached-private', fn () => response('x', 200, ['Cache-Control' => 'private, max-age=300']));
    signedIn(staffMember());

    $cache = (string) $this->get('/__cached-private')->headers->get('Cache-Control');

    expect($cache)->toContain('max-age=300')->not->toContain('no-store');
});

it('does not add a second frame-ancestors to a policy that has one', function () {
    Route::middleware(['web', SecurityHeaders::class])->get('/__own-frames', fn () => response('x', 200, [
        'Content-Security-Policy' => "frame-ancestors 'self'",
    ]));

    expect($this->get('/__own-frames')->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'self'");
});

it('allows the Stripe subdomains for scripts', function () {
    expect(SecurityHeaders::policy('abc'))->toContain('https://*.js.stripe.com');
});

it('puts the nonce only on the known framework scripts, never on any other inline script', function () {
    Route::get('/_inline-scripts', fn () => response('<html><script>const loadDarkMode = () => { 1 }</script><script>alert(1)</script><script>window.filamentData = []; alert(2)</script><script>loadDarkMode()\nalert(1)</script><script>window.filamentData = {"a":1};</script><script src="/x.js"></script><script nonce="keep">b</script></html>'))->middleware(SecurityHeaders::class);

    $response = $this->get('/_inline-scripts');
    $nonce = preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy-Report-Only'), $m) === 1 ? $m[1] : '';
    $body = $response->getContent();

    expect($nonce)->not->toBe('')->and($body)->not->toMatch('/<script nonce="[^"]+">const loadDarkMode/')->toContain('<script>alert(1)</script>')->toContain('<script>window.filamentData = []; alert(2)</script>')->toContain('<script>loadDarkMode()\nalert(1)</script>')->toContain('<script nonce="'.$nonce.'">window.filamentData = {"a":1};</script>')->toContain('<script src="/x.js">')->toContain('<script nonce="keep">');
});

it('gives no nonce to a script that comes from user text on a real page', function () {
    app(StaffRoles::class)->seedRoles();
    $contract = Contract::factory()->create(['name' => '<script>alert(1)</script>', 'client_name' => '<script>alert(1)</script>']);
    signedIn(builderStaff());

    $html = $this->get("/admin/contracts/{$contract->slug}/edit")->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert(1)</script>')->not->toMatch('/<script nonce="[^"]*">\s*alert\(1\)/');
});

it('allows the Vite dev origin only locally while the hot file exists', function () {
    $hot = public_path('hot');
    file_put_contents($hot, 'http://[::1]:5173');

    try {
        app()->detectEnvironment(fn () => 'local');
        expect(SecurityHeaders::policy('n'))->toContain('http://[::1]:5173')->toContain('ws://[::1]:5173');

        app()->detectEnvironment(fn () => 'production');
        expect(SecurityHeaders::policy('n'))->not->toContain('5173');
    } finally {
        @unlink($hot);
        app()->detectEnvironment(fn () => 'testing');
    }
    expect(SecurityHeaders::policy('n'))->not->toContain('5173');
});

it('gives the real Filament page exactly four nonced inline scripts and no bare one', function () {
    app(StaffRoles::class)->seedRoles();
    $contract = Contract::factory()->create(['name' => 'Nonce check']);
    signedIn(builderStaff());

    $response = $this->get("/admin/contracts/{$contract->slug}/edit")->assertOk();
    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy-Report-Only'), $nonce);
    preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/is', $response->getContent(), $scripts, PREG_SET_ORDER);
    $inline = collect($scripts)->filter(fn (array $s): bool => trim($s[2]) !== '' && ! str_contains($s[1], 'src=') && preg_match('/application\/(ld\+)?json/i', $s[1]) !== 1);

    expect($inline->filter(fn (array $s): bool => str_contains($s[1], 'nonce="'.$nonce[1].'"'))->count())->toBe(4)
        ->and($inline->reject(fn (array $s): bool => str_contains($s[1], 'nonce='))->map(fn (array $s): string => mb_substr(trim($s[2]), 0, 80))->values()->all())->toBe([]);
});
