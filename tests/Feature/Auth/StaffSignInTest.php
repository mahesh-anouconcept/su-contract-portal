<?php

use App\Filament\Auth\Login;
use App\Models\Audit;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

const STAFF_PASSWORD = 'correct horse battery staple';

beforeEach(fn () => usePanel('lunar'));

/**
 * One sign-in attempt. Livewire's test requests always come from 127.0.0.1, so an attempt "from a
 * new address" clears Filament's per-address limit first, exactly as a fresh address would find it.
 */
function staffLogin(string $email, string $password = STAFF_PASSWORD, bool $fromNewAddress = false): Testable
{
    if ($fromNewAddress) {
        RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
    }

    return Livewire::test(Login::class)
        ->fillForm(['email' => $email, 'password' => $password])
        ->call('authenticate');
}

/** @param array<int, string> $codes */
function withRecoveryCodes(Staff $staff, array $codes): void
{
    $provider = Filament::getPanel('lunar')->getMultiFactorAuthenticationProviders()['app'];
    $provider->saveRecoveryCodes($staff, $codes);
}

it('signs an admin in with password and app code, and regenerates the session', function () {
    $staff = staffMember();
    $before = session()->getId();

    staffLogin($staff->email)
        ->assertHasNoFormErrors()
        ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value) => filled($value))
        ->fillForm(['app' => ['code' => totp($staff)]], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasNoErrors()
        ->assertRedirect('/admin');

    $this->assertAuthenticatedAs($staff, 'staff');
    expect(session()->getId())->not->toBe($before);
});

it('signs an admin without MFA in, and the panel then forces MFA setup', function () {
    $staff = staffMember(mfa: false);

    staffLogin($staff->email)->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($staff, 'staff');
    $this->get('/admin/dashboard')->assertRedirect('/admin/multi-factor-authentication/set-up');
});

it('refuses a wrong app code', function () {
    $staff = staffMember();

    staffLogin($staff->email)
        ->fillForm(['app' => ['code' => '000000']], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasErrors();

    $this->assertGuest('staff');
});

it('refuses staff without a role, pending, deactivated and deleted staff with the same failure as a wrong password', function (Closure $makeStaff) {
    $staff = $makeStaff();

    staffLogin($staff->email)->assertHasFormErrors(['email']);
    $this->assertGuest('staff');
})->with([
    'no role' => [fn () => staffMember(roles: [])],
    'deactivated' => [fn () => staffMember(['deactivated_at' => now()])],
    'pending' => [fn () => staffMember(['activated_at' => null])],
    'deleted' => [fn () => tap(staffMember())->delete()],
]);

it('accepts a recovery code once and audits its use without secrets', function () {
    $staff = staffMember();
    withRecoveryCodes($staff, ['recovery-code-one', 'recovery-code-two']);
    $auditsBefore = DB::table('audits')->count();

    staffLogin($staff->email)
        ->fillForm(['app' => ['useRecoveryCode' => true, 'recoveryCode' => 'recovery-code-one']], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasNoErrors();

    $this->assertAuthenticatedAs($staff, 'staff');
    $audit = DB::table('audits')->where('event', 'recovery_code_used')->sole();
    expect(DB::table('audits')->count())->toBe($auditsBefore + 1)
        ->and($audit->auditable_type)->toBe('staff')
        ->and((int) $audit->auditable_id)->toBe($staff->id)
        ->and($audit->contract_id)->toBeNull()
        ->and($audit->old_values.$audit->new_values)->not->toContain('recovery-code')
        ->and($staff->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);
});

it('keeps the recovery code when its audit row cannot be written', function () {
    $staff = staffMember();
    withRecoveryCodes($staff, ['recovery-code-one']);
    Audit::creating(fn () => throw new RuntimeException('audit unavailable'));

    expect(fn () => staffLogin($staff->email)
        ->fillForm(['app' => ['useRecoveryCode' => true, 'recoveryCode' => 'recovery-code-one']], 'multiFactorChallengeForm')
        ->call('authenticate'))->toThrow(RuntimeException::class, 'audit unavailable');

    $this->assertGuest('staff');
    expect($staff->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);
});

it('locks sign-in from one address after 5 attempts a minute (Filament limit)', function () {
    $staff = staffMember(mfa: false);

    foreach (range(1, 5) as $attempt) {
        staffLogin($staff->email, 'wrong password')->assertHasFormErrors(['email']);
    }

    staffLogin($staff->email)->assertNotified();
    $this->assertGuest('staff');
});

it('locks an account after 10 failures in 15 minutes, across addresses and email letter case', function () {
    $staff = staffMember(mfa: false);
    $other = staffMember(mfa: false);

    foreach (range(1, 10) as $attempt) {
        staffLogin($attempt % 2 ? Str::upper($staff->email) : $staff->email, 'wrong password', fromNewAddress: true)
            ->assertHasFormErrors(['email']);
    }

    staffLogin($staff->email, fromNewAddress: true)->assertNotified();
    $this->assertGuest('staff');

    staffLogin($other->email, fromNewAddress: true)->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($other, 'staff');

    $this->travel(16)->minutes();
    auth('staff')->logout();
    staffLogin($staff->email, fromNewAddress: true)->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($staff, 'staff');
});

it('keeps the account lock per guard', function () {
    $staff = staffMember(mfa: false);

    foreach (range(1, 10) as $attempt) {
        staffLogin($staff->email, 'wrong password', fromNewAddress: true);
    }

    usePanel('portal');
    RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|127.0.0.1'));
    Livewire::test(Login::class)
        ->fillForm(['email' => $staff->email, 'password' => 'wrong password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email'])
        ->assertNotNotified();
});

it('ends other staff sessions when the password changes', function () {
    $staff = staffMember();
    $this->actingAs($staff, 'staff');
    $this->get('/admin/dashboard')->assertOk();

    $staff->forceFill(['password' => 'a different long passphrase'])->save();

    $this->get('/admin/dashboard')->assertRedirect('/admin');
    $this->assertGuest('staff');
});

it('offers no "remember me", so a cookie can never skip the password and app code', function () {
    Livewire::test(Login::class)->assertFormFieldDoesNotExist('remember');
});

it('audits staff app MFA enrolment and removal without the secret, and rolls back if the audit fails', function () {
    $staff = staffMember(mfa: false);
    $provider = Filament::getPanel('lunar')->getMultiFactorAuthenticationProviders()['app'];

    $provider->saveSecret($staff, 'JBSWY3DPEHPK3PXP');
    $provider->saveSecret($staff, null);

    $audits = DB::table('audits')->where('auditable_type', 'staff')->where('event', 'like', 'app_authentication_%')->orderBy('id')->get();
    expect($audits->pluck('event')->all())->toBe(['app_authentication_enabled', 'app_authentication_disabled'])
        ->and($audits->map(fn (object $audit) => $audit->old_values.$audit->new_values)->implode('|'))->not->toContain('JBSWY3DPEHPK3PXP');

    Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
    expect(fn () => $provider->saveSecret($staff, 'JBSWY3DPEHPK3PXP'))->toThrow(RuntimeException::class);
    expect(Staff::findOrFail($staff->id)->getAppAuthenticationSecret())->toBeNull();
});

it('writes no credential change when staff sign in and out, even with an outdated password hash', function () {
    $staff = staffMember(mfa: false);
    // An older work factor, as left by a past configuration: written raw, because the cast refuses it.
    DB::table('lunar_staff')->where('id', $staff->id)->update(['password' => password_hash(STAFF_PASSWORD, PASSWORD_BCRYPT, ['cost' => 5])]);
    expect(Hash::needsRehash((string) DB::table('lunar_staff')->where('id', $staff->id)->value('password')))->toBeTrue();
    $credentials = fn () => (array) DB::table('lunar_staff')->where('id', $staff->id)
        ->first(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes']);
    $before = $credentials();

    staffLogin($staff->email)->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($staff, 'staff');
    $this->post('/admin/logout');
    $this->assertGuest('staff');

    expect($credentials())->toBe($before)
        ->and(config('hashing.rehash_on_login'))->toBeFalse();
});

it('pads sign-in and reset responses to at least one second, so timing reveals nothing', function () {
    expect(config('auth.timebox_duration'))->toBeGreaterThanOrEqual(1_000_000);
});
