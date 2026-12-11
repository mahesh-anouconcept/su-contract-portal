<?php

use App\Filament\Auth\RequestPasswordReset;
use App\Notifications\PasswordReset;
use App\Support\CanonicalUrl;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

afterEach(function () {
    SymfonyRequest::setTrustedHosts([]);
    URL::forceRootUrl(null);
});

it('refuses a forged Host header outside local and testing, and serves the real one', function () {
    config(['app.url' => 'https://portal.example']);
    app()->detectEnvironment(fn () => 'production');

    $this->call('GET', '/login', [], [], [], ['HTTP_HOST' => 'evil.test'])->assertStatus(400);
    $this->call('GET', '/login', [], [], [], ['HTTP_HOST' => 'portal.example.evil.test'])->assertStatus(400);
    $this->call('GET', '/login', [], [], [], ['HTTP_HOST' => 'portal.example', 'HTTPS' => 'on'])->assertOk();
});

it('builds every link on the APP_URL host, whatever Host the request carried', function () {
    config(['app.url' => 'https://portal.example']);
    CanonicalUrl::apply();

    $this->call('GET', '/login', [], [], [], ['HTTP_HOST' => 'evil.test']);

    $reset = URL::temporarySignedRoute('filament.portal.auth.password-reset.reset', now()->addHour(), ['email' => 'a@b.test', 'token' => 'x']);

    expect($reset)->toStartWith('https://portal.example/')
        ->and(url('/anything'))->toStartWith('https://portal.example/');
});

it('never mails a reset link on a forged host', function () {
    config(['app.url' => 'https://portal.example']);
    CanonicalUrl::apply();
    $staff = staffMember();
    Notification::fake();
    usePanel('lunar');

    // The page runs inside a request that arrived with a forged Host: the link still uses APP_URL.
    request()->headers->set('HOST', 'evil.test');
    Livewire\Livewire::test(RequestPasswordReset::class)
        ->fillForm(['email' => $staff->email])
        ->call('request');

    Notification::assertSentTo($staff, PasswordReset::class, function ($notification) {
        $url = (new ReflectionProperty($notification, 'url'))->getValue($notification);

        return str_starts_with($url, 'https://portal.example/') && ! str_contains($url, 'evil.test');
    });
});

it('builds https links on the canonical host in production, even for a request over http', function () {
    $this->app['env'] = 'production';
    config(['app.url' => 'https://portal.example']);
    CanonicalUrl::apply();

    $this->call('GET', '/login', [], [], [], ['HTTP_HOST' => 'portal.example']);

    $signed = URL::temporarySignedRoute('filament.portal.auth.password-reset.reset', now()->addHour(), ['email' => 'a@b.test', 'token' => 'x']);

    expect($signed)->toStartWith('https://portal.example/')
        ->and(url('/invite'))->toBe('https://portal.example/invite')
        ->and(route('filament.portal.auth.login'))->toStartWith('https://portal.example/');
});
