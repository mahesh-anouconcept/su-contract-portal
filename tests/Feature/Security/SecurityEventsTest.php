<?php

use App\Filament\Auth\Login;
use App\Models\Audit;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Security\SecurityEvents;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    usePanel('lunar');
    config(['session.lifetime' => 30]);
});

function secFailedSignIn(string $email, string $password = 'wrong password here'): Testable
{
    RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));

    return Livewire::test(Login::class)->fillForm(['email' => $email, 'password' => $password])->call('authenticate');
}

/** @return Collection<int, Audit> */
function secAuditRows(string $event): Collection
{
    return Audit::query()->withoutGlobalScopes()->where('event', $event)->get();
}

it('writes an audit row for a failed sign-in with a hashed email, the guard and the address, and no password', function () {
    $staff = staffMember();

    secFailedSignIn($staff->email, 'a-very-wrong-password-value');

    $row = secAuditRows('sign_in_failed')->sole();
    $raw = json_encode($row->getAttributes(), JSON_THROW_ON_ERROR);

    expect($row->new_values)->toBe(['guard' => 'staff', 'email_hash' => SecurityEvents::emailHash($staff->email)])
        ->and($row->ip_address)->toBe('127.0.0.1')
        ->and($row->contract_id)->toBeNull()
        ->and($raw)->not->toContain($staff->email)
        ->and($raw)->not->toContain('a-very-wrong-password-value');
});

it('audits a failed sign-in for an unknown email the same way', function () {
    secFailedSignIn('nobody@example.com');

    expect(secAuditRows('sign_in_failed')->sole()->new_values['email_hash'])->toBe(SecurityEvents::emailHash('Nobody@Example.com '));
});

it('audits a wrong one-time code as its own event', function () {
    $staff = staffMember();

    secFailedSignIn($staff->email, 'correct horse battery staple')
        ->fillForm(['app' => ['code' => '000000']], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasErrors();

    $row = secAuditRows('mfa_code_failed')->sole();
    $raw = json_encode($row->getAttributes(), JSON_THROW_ON_ERROR);

    expect($row->new_values['email_hash'])->toBe(SecurityEvents::emailHash($staff->email))
        ->and($raw)->not->toContain('000000')->not->toContain('correct horse');
    expect(secAuditRows('sign_in_failed'))->toHaveCount(0);
});

it('audits the lockout on the 10th failure and alerts the super admins once', function () {
    Notification::fake();
    $admin = superAdmin();
    $other = superAdmin();
    $target = staffMember();

    foreach (range(1, 12) as $ignored) {
        secFailedSignIn($target->email);
    }

    expect(secAuditRows('account_locked'))->toHaveCount(1)
        ->and(secAuditRows('sign_in_failed'))->toHaveCount(10);
    Notification::assertSentOnDemandTimes(SecurityAlert::class, 2); // two super admins, one alert
    Notification::assertSentOnDemand(SecurityAlert::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === $admin->email);
    Notification::assertSentOnDemand(SecurityAlert::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === $other->email);
});

it('audits a client sign-in failure on the web guard', function () {
    usePanel('portal');
    $user = User::factory()->create();

    secFailedSignIn($user->email);

    expect(secAuditRows('sign_in_failed')->sole()->new_values['guard'])->toBe('web');
});

it('audits a logout, with the person as the actor', function () {
    $staff = signedIn(staffMember());

    auth('staff')->logout();

    $row = secAuditRows('logout')->sole();

    expect($row->user_id)->toBe($staff->id)->and($row->user_type)->toBe($staff->getMorphClass())
        ->and($row->new_values)->toBe(['guard' => 'staff']);
});

it('audits the logout that ends an expired session', function () {
    signedIn(staffMember());
    $this->get('/admin/dashboard')->assertSuccessful();
    $this->travel(31)->minutes();

    $this->get('/admin/dashboard')->assertRedirect('/admin');

    expect(secAuditRows('logout'))->toHaveCount(1);
});

it('reports a refused request in the log without the address or token', function () {
    Log::spy();
    $this->actingAs(User::factory()->create(), 'web');

    $this->get('/?token=abc')->assertForbidden();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Access refused'
        && ! str_contains(json_encode($context), 'abc'));
});
