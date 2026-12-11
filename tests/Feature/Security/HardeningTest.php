<?php

use App\Branding\ContractBranding;
use App\Health\BackupPasswordCheck;
use App\Models\User;
use App\Notifications\AccountChanged;
use App\Rules\WithinBcryptLimit;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Spatie\Health\Enums\Status;
use Spatie\Health\Facades\Health;

it('turns on strict authorization for the client panel, as the staff panel already has', function () {
    expect(Filament::getPanel('portal')->isAuthorizationStrict())->toBeTrue()
        ->and(Filament::getPanel('lunar')->isAuthorizationStrict())->toBeTrue();
});

it('refuses a password over 72 bytes, counting bytes and not characters', function () {
    fakeBreachCheck();
    $rules = fn (string $value) => Validator::make(['password' => $value], ['password' => Password::default()])->passes();

    expect($rules(str_repeat('a', 72)))->toBeTrue()
        ->and($rules(str_repeat('a', 73)))->toBeFalse()
        ->and($rules(str_repeat('é', 36)))->toBeTrue()   // 72 bytes
        ->and($rules(str_repeat('é', 37)))->toBeFalse(); // 74 bytes, 37 characters

    $failed = Validator::make(['password' => str_repeat('a', 73)], ['password' => [new WithinBcryptLimit]]);
    expect($failed->errors()->first('password'))->toContain('72 bytes');
});

it('still requires 12 characters and checks the breach list', function () {
    fakeBreachCheck();
    expect(Validator::make(['password' => str_repeat('a', 11)], ['password' => Password::default()])->passes())->toBeFalse()
        ->and(Validator::make(['password' => str_repeat('a', 12)], ['password' => Password::default()])->passes())->toBeTrue();

});

it('refuses a password found in a breach', function () {
    // The k-anonymity answer lists the hash suffix with a count.
    $sha = strtoupper(sha1('correct horse battery staple'));
    Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($sha, 5).':9001')]);

    expect(Validator::make(['password' => 'correct horse battery staple'], ['password' => Password::default()])->passes())->toBeFalse();
});

it('still refuses a logo that is not a PNG, JPG or WebP', function () {
    $store = new ReflectionMethod(ContractBranding::class, 'storeLogo');
    $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    expect(fn () => $store->invoke(null, $svg))->toThrow(ValidationException::class);
});

it('fails the production health check when the backup password is empty', function () {
    config(['backup.backup.password' => null]);
    expect(BackupPasswordCheck::new()->run()->status)->toBe(Status::failed());

    config(['backup.backup.password' => 'a-long-random-backup-password']);
    expect(BackupPasswordCheck::new()->run()->status)->toBe(Status::ok());
});

it('registers the backup password check in production only', function () {
    $registered = fn () => collect(Health::registeredChecks())->contains(fn ($check) => $check instanceof BackupPasswordCheck && $check->shouldRun());

    expect($registered())->toBeFalse(); // testing environment
});

it('commits the npm lockfile and audits it in CI', function () {
    expect(file_exists(base_path('package-lock.json')))->toBeTrue();

    $workflow = (string) file_get_contents(base_path('.github/workflows/checks.yml'));
    expect($workflow)->toContain('npm ci')->toContain('npm audit --audit-level=high');
});

describe('tells the person when their sign-in details change', function () {
    beforeEach(fn () => Notification::fake());

    it('emails a staff member when their password changes, and says nothing else changed', function () {
        $staff = staffMember();

        $staff->forceFill(['password' => 'another long passphrase'])->save();

        Notification::assertSentOnDemand(AccountChanged::class, function (AccountChanged $n, $channels, $notifiable) use ($staff) {
            return $notifiable->routes['mail'] === $staff->email && secChangesOf($n) === ['password'];
        });
    });

    it('emails the old address when the email changes', function () {
        $staff = staffMember();
        $old = $staff->email;

        $staff->forceFill(['email' => 'new-address@example.com'])->save();

        Notification::assertSentOnDemand(AccountChanged::class, fn (AccountChanged $n, $c, $notifiable) => $notifiable->routes['mail'] === $old && secChangesOf($n) === ['email address']);
    });

    it('still emails the old address when the new address merely ends in .invalid', function () {
        $staff = staffMember();
        $old = $staff->email;

        $staff->forceFill(['email' => 'someone@evil.invalid'])->save();

        Notification::assertSentOnDemand(AccountChanged::class, fn (AccountChanged $n, $c, $notifiable) => $notifiable->routes['mail'] === $old);
    });

    it('sends no notice to a removed placeholder address when the email changes to it', function () {
        $staff = staffMember();

        $staff->forceFill(['email' => 'gone@removed.invalid'])->save();

        Notification::assertNothingSent();
    });

    it('emails a staff member when their app code is removed or replaced', function () {
        $staff = staffMember();

        $staff->forceFill(['app_authentication_secret' => null])->save();

        Notification::assertSentOnDemand(AccountChanged::class, fn (AccountChanged $n) => secChangesOf($n) === ['authenticator app']);
    });

    it('emails a client person when their password changes', function () {
        $user = User::query()->findOrFail(clientWorld()['owner']->user_id);

        $user->forceFill(['password' => 'another long passphrase'])->save();

        Notification::assertSentOnDemand(AccountChanged::class, fn (AccountChanged $n, $c, $notifiable) => $notifiable->routes['mail'] === $user->email);
    });

    it('stays quiet when an app code is first enrolled', function () {
        $staff = staffMember(mfa: false);

        $staff->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

        Notification::assertNothingSent();
    });

    it('stays quiet for a name change, a session version change and an invitation setting the first password', function () {
        $staff = staffMember();
        $staff->forceFill(['first_name' => 'Renamed', 'session_version' => 5])->save();

        $pending = staffMember(['activated_at' => null]);
        $pending->forceFill(['password' => 'a first long passphrase', 'activated_at' => now()])->save();

        Notification::assertNothingSent();
    });

    it('never says what the new value is', function () {
        $content = (new ReflectionMethod(AccountChanged::class, 'content'))->invoke(new AccountChanged(['password']));

        expect(json_encode($content))->not->toContain('passphrase');
    });
});

/** @return list<string> */
function secChangesOf(AccountChanged $notification): array
{
    return (fn () => $this->changes)->call($notification);
}
