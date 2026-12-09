<?php

use App\Auth\StepUp;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->staff = staffMember();
    $this->actingAs($this->staff, 'staff');
    $this->stepUp = app(StepUp::class);
});

it('grants a correct code once, for its own action and target only', function () {
    expect($this->stepUp->confirm('staff', 'restore', 7, totp($this->staff)))->toBeTrue()
        ->and($this->stepUp->consume('staff', 'restore', 8))->toBeFalse()
        ->and($this->stepUp->consume('staff', 'delete-contract', 7))->toBeFalse()
        ->and($this->stepUp->consume('staff', 'restore', 7))->toBeTrue()
        ->and($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();
});

it('refuses a reused code, even for another action', function () {
    $code = totp($this->staff);

    expect($this->stepUp->confirm('staff', 'restore', 7, $code))->toBeTrue()
        ->and($this->stepUp->confirm('staff', 'delete-contract', 7, $code))->toBeFalse()
        ->and($this->stepUp->consume('staff', 'delete-contract', 7))->toBeFalse();
});

it('refuses a wrong code and a recovery code', function () {
    $provider = Filament::getPanel('lunar')->getMultiFactorAuthenticationProviders()['app'];
    $provider->saveRecoveryCodes($this->staff, ['recovery-code-one']);

    expect($this->stepUp->confirm('staff', 'restore', 7, '000000'))->toBeFalse()
        ->and($this->stepUp->confirm('staff', 'restore', 7, 'recovery-code-one'))->toBeFalse()
        ->and($this->stepUp->consume('staff', 'restore', 7))->toBeFalse()
        ->and($this->staff->fresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);
});

it('expires an unused grant after 5 minutes', function () {
    $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff));

    $this->travel(301)->seconds();

    expect($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();
});

it('binds the grant to the session and to the principal on that guard', function () {
    $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff));

    session()->setId(str_repeat('a', 40));
    expect($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();
});

it('does not let another principal or guard use the grant', function () {
    $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff));

    $this->actingAs(staffMember(), 'staff');
    expect($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();

    $this->actingAs(User::factory()->create(), 'web');
    expect($this->stepUp->consume('web', 'restore', 7))->toBeFalse();
});

it('refuses principals without enrolled MFA and signed-out guards', function () {
    $this->actingAs(staffMember(mfa: false), 'staff');
    expect($this->stepUp->confirm('staff', 'restore', 7, '123456'))->toBeFalse();

    auth('staff')->logout();
    expect($this->stepUp->confirm('staff', 'restore', 7, '123456'))->toBeFalse()
        ->and($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();
});

it('throttles attempts to 5 a minute per principal', function () {
    foreach (range(1, 5) as $attempt) {
        $this->stepUp->confirm('staff', 'restore', 7, '000000');
    }

    expect(fn () => $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff)))
        ->toThrow(ThrottleRequestsException::class);
    expect($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();
});

it('does not consume a grant whose lock another request holds', function () {
    $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff));
    $lock = Cache::lock($this->stepUp->lockName('staff', 'restore', 7), 10);
    $lock->get();

    expect($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();

    $lock->release();
    expect($this->stepUp->consume('staff', 'restore', 7))->toBeTrue();
});

it('runs on a cache store that supports locks, the database store in production', function () {
    expect(Cache::getStore())->toBeInstanceOf(LockProvider::class)
        ->and(Cache::store('database')->getStore())->toBeInstanceOf(LockProvider::class)
        ->and(file_get_contents(base_path('.env.example')))->toContain("\nCACHE_STORE=database\n");
});
