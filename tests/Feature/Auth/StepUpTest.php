<?php

use App\Auth\StepUp;
use App\Models\Audit;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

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

function wrongCodes(int $count): void
{
    foreach (range(1, $count) as $ignored) {
        try {
            app(StepUp::class)->confirm('staff', 'restore', 7, '000000');
        } catch (ThrottleRequestsException) {
        }
    }
}

it('locks step-up for 15 minutes after 5 wrong codes, even for a valid code, then releases', function () {
    wrongCodes(5);
    $this->travel(61)->seconds(); // past the per-minute limit, inside the lock

    expect(fn () => $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff)))
        ->toThrow(ThrottleRequestsException::class, 'locked')
        ->and($this->stepUp->consume('staff', 'restore', 7))->toBeFalse();

    $this->travel(13)->minutes();
    expect(fn () => $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff)))->toThrow(ThrottleRequestsException::class);

    $this->travel(2)->minutes();
    expect($this->stepUp->confirm('staff', 'restore', 7, totp($this->staff)))->toBeTrue();
});

it('keeps the lock per person: another staff member is not locked', function () {
    wrongCodes(5);
    $this->actingAs($other = staffMember(), 'staff');

    expect($this->stepUp->confirm('staff', 'restore', 7, totp($other)))->toBeTrue();
});

it('ends the person’s sessions and logs critically after 10 wrong codes in an hour', function () {
    Log::spy();
    $before = (int) $this->staff->fresh()->session_version;

    wrongCodes(5);
    expect((int) $this->staff->fresh()->session_version)->toBe($before);

    $this->travel(16)->minutes();
    wrongCodes(5);

    expect((int) $this->staff->fresh()->session_version)->toBe($before + 1);
    Log::shouldHaveReceived('critical')->once();
});

it('accepts only a code within one step of now, so a code 2 steps away is refused', function () {
    expect($this->stepUp->confirm('staff', 'restore', 7, totp($this->staff, 2)))->toBeFalse()
        ->and($this->stepUp->confirm('staff', 'restore', 7, totp($this->staff, -2)))->toBeFalse()
        ->and($this->stepUp->confirm('staff', 'restore', 7, totp($this->staff, 1)))->toBeTrue();
});

it('refuses a code already used at sign-in', function () {
    $code = totp($this->staff);
    expect(AppAuthentication::make()->verifyCode($code, $this->staff->getAppAuthenticationSecret(), shouldPreventCodeReuse: true))->toBeTrue();

    expect($this->stepUp->confirm('staff', 'restore', 7, $code))->toBeFalse();
});

it('audits each grant and refusal with actor, action and target, never the code', function () {
    $this->stepUp->confirm('staff', 'restore', 7, '123456');
    $code = totp($this->staff);
    $this->stepUp->confirm('staff', 'restore', 7, $code);

    $rows = Audit::query()->withoutGlobalScopes()->whereIn('event', ['step_up_refused', 'step_up_granted'])->orderBy('id')->get();

    expect($rows->pluck('event')->all())->toBe(['step_up_refused', 'step_up_granted'])
        ->and($rows->every(fn ($row) => $row->user_id === $this->staff->id && $row->new_values === ['action' => 'restore', 'target' => '7']))->toBeTrue()
        ->and(json_encode($rows->toArray()))->not->toContain($code)->not->toContain('123456');
});

it('writes one locked audit row per lock period, however many attempts are refused', function () {
    wrongCodes(5);

    foreach (range(1, 3) as $ignored) {
        $this->travel(61)->seconds();

        try {
            $this->stepUp->confirm('staff', 'restore', 7, totp($this->staff));
        } catch (ThrottleRequestsException) {
        }
    }

    expect(Audit::query()->withoutGlobalScopes()->where('event', 'step_up_locked')->count())->toBe(1);
});
