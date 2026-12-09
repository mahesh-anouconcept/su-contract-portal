<?php

use App\Filament\Auth\Login;
use App\Models\Audit;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

const STAFF_PASSWORD = 'correct horse battery staple';

beforeEach(fn () => usePanel('lunar'));

function staffLoginFrom(string $ip, string $email, string $password = STAFF_PASSWORD): Testable
{
    request()->server->set('REMOTE_ADDR', $ip);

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

    staffLoginFrom('10.0.0.1', $staff->email)
        ->assertHasNoFormErrors()
        ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value) => filled($value))
        ->fillForm(['code' => totp($staff)], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasNoErrors()
        ->assertRedirect('/lunar');

    $this->assertAuthenticatedAs($staff, 'staff');
    expect(session()->getId())->not->toBe($before);
});

it('signs an admin without MFA in, and the panel then forces MFA setup', function () {
    $staff = staffMember(mfa: false);

    staffLoginFrom('10.0.0.1', $staff->email)->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($staff, 'staff');
    $this->get('/lunar')->assertRedirect('/lunar/multi-factor-authentication/set-up');
});

it('refuses a wrong app code', function () {
    $staff = staffMember();

    staffLoginFrom('10.0.0.1', $staff->email)
        ->fillForm(['code' => '000000'], 'multiFactorChallengeForm')
        ->call('authenticate')
        ->assertHasErrors();

    $this->assertGuest('staff');
});

it('refuses non-admin, pending and deleted staff with the same failure as a wrong password', function (Closure $makeStaff) {
    $staff = $makeStaff();

    staffLoginFrom('10.0.0.1', $staff->email)->assertHasFormErrors(['email']);
    $this->assertGuest('staff');
})->with([
    'non-admin' => [fn () => staffMember(['admin' => false])],
    'pending' => [fn () => staffMember(['activated_at' => null])],
    'deleted' => [fn () => tap(staffMember())->delete()],
]);

it('accepts a recovery code once and audits its use without secrets', function () {
    $staff = staffMember();
    withRecoveryCodes($staff, ['recovery-code-one', 'recovery-code-two']);
    $auditsBefore = DB::table('audits')->count();

    staffLoginFrom('10.0.0.1', $staff->email)
        ->fillForm(['useRecoveryCode' => true, 'recoveryCode' => 'recovery-code-one'], 'multiFactorChallengeForm')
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

    expect(fn () => staffLoginFrom('10.0.0.1', $staff->email)
        ->fillForm(['useRecoveryCode' => true, 'recoveryCode' => 'recovery-code-one'], 'multiFactorChallengeForm')
        ->call('authenticate'))->toThrow(RuntimeException::class, 'audit unavailable');

    $this->assertGuest('staff');
    expect($staff->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);
});

it('locks sign-in from one address after 5 attempts a minute (Filament limit)', function () {
    $staff = staffMember(mfa: false);

    foreach (range(1, 5) as $attempt) {
        staffLoginFrom('10.0.0.1', $staff->email, 'wrong password')->assertHasFormErrors(['email']);
    }

    staffLoginFrom('10.0.0.1', $staff->email)->assertNotified();
    $this->assertGuest('staff');
});

it('locks an account after 10 failures in 15 minutes, across addresses and email letter case', function () {
    $staff = staffMember(mfa: false);
    $other = staffMember(mfa: false);

    foreach (range(1, 10) as $attempt) {
        staffLoginFrom("10.0.1.{$attempt}", $attempt % 2 ? Str::upper($staff->email) : $staff->email, 'wrong password')
            ->assertHasFormErrors(['email']);
    }

    staffLoginFrom('10.0.2.1', $staff->email)->assertNotified();
    $this->assertGuest('staff');

    staffLoginFrom('10.0.2.2', $other->email)->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($other, 'staff');

    $this->travel(16)->minutes();
    auth('staff')->logout();
    staffLoginFrom('10.0.2.3', $staff->email)->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($staff, 'staff');
});

it('keeps the account lock per guard', function () {
    $staff = staffMember(mfa: false);

    foreach (range(1, 10) as $attempt) {
        staffLoginFrom("10.0.1.{$attempt}", $staff->email, 'wrong password');
    }

    usePanel('portal');
    request()->server->set('REMOTE_ADDR', '10.0.3.1');
    Livewire::test(Login::class)
        ->fillForm(['email' => $staff->email, 'password' => 'wrong password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email'])
        ->assertNotNotified();
});
