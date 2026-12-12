<?php

use App\Auth\StaffRoles;
use App\Filament\Auth\Login;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/**
 * The sign-in page at /admin, driven through the real stack: the page, then the browser's own
 * request to /livewire/update, which runs the persistent middleware of the route the page came from.
 * (Livewire::test skips that step, so it cannot catch a sign-in form that cannot submit.)
 */
function signInPage($test): array
{
    $html = $test->get('/admin')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $snapshot);
    preg_match('/name="csrf-token" content="([^"]+)"/', $html, $token);

    return [html_entity_decode($snapshot[1], ENT_QUOTES), $token[1]];
}

function livewireCall($test, string $snapshot, string $token, array $updates, string $method): TestResponse
{
    return $test->withHeaders(['X-Livewire' => 'true', 'X-CSRF-TOKEN' => $token])->postJson('/livewire/update', [
        '_token' => $token,
        'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => $method, 'params' => []]]]],
    ]);
}

it('submits the sign-in form at /admin through /livewire/update and reaches the app code step', function () {
    $staff = staffMember();
    [$snapshot, $token] = signInPage($this);

    $response = livewireCall($this, $snapshot, $token, ['data.email' => $staff->email, 'data.password' => 'correct horse battery staple'], 'authenticate');

    $response->assertOk();
    $component = $response->json('components.0');
    expect($component['snapshot'])->toContain('userUndertakingMultiFactorAuthentication')
        ->and(json_decode($component['snapshot'], true)['data']['userUndertakingMultiFactorAuthentication'])->not->toBeNull();
    $this->assertGuest('staff');
});

it('signs in with a valid app code through /livewire/update', function () {
    $staff = staffMember();
    [$snapshot, $token] = signInPage($this);
    $step = livewireCall($this, $snapshot, $token, ['data.email' => $staff->email, 'data.password' => 'correct horse battery staple'], 'authenticate')->assertOk()->json('components.0.snapshot');

    $done = livewireCall($this, $step, $token, ['data.multiFactor.app.code' => totp($staff)], 'authenticate');

    $done->assertOk();
    $this->assertAuthenticated('staff');
});

it('refuses a wrong app code through /livewire/update and stays signed out', function () {
    $staff = staffMember();
    [$snapshot, $token] = signInPage($this);
    $step = livewireCall($this, $snapshot, $token, ['data.email' => $staff->email, 'data.password' => 'correct horse battery staple'], 'authenticate')->json('components.0.snapshot');

    livewireCall($this, $step, $token, ['data.multiFactor.app.code' => '000000'], 'authenticate')->assertOk();

    $this->assertGuest('staff');
});

it('refuses repeated wrong passwords through /livewire/update and counts them toward the account lock', function () {
    $staff = staffMember();
    RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
    [$snapshot, $token] = signInPage($this);

    $statuses = [];
    for ($i = 0; $i < 7; $i++) {
        $response = livewireCall($this, $snapshot, $token, ['data.email' => $staff->email, 'data.password' => 'wrong password'], 'authenticate');
        $statuses[] = $response->status();
    }

    expect($statuses)->each->toBe(200);
    $this->assertGuest('staff');
    expect(RateLimiter::tooManyAttempts('sign-in:account:'.hash('sha256', StaffRoles::GUARD.'|'.mb_strtolower($staff->email)), 10))->toBeFalse();
});
