<?php

use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Models\Audit;
use App\Models\User;
use App\Notifications\PasswordReset;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

const NEW_PASSWORD = 'a long and fresh passphrase';

/** Submits the request form and returns what the page showed. */
function requestResetFor(string $panel, string $email): string
{
    Cache::flush(); // the per-address limit is not under test here
    usePanel($panel);
    $page = Livewire::test(RequestPasswordReset::class)
        ->fillForm(['email' => $email])
        ->call('request')
        ->assertHasNoFormErrors();

    return json_encode(session('filament.notifications'), JSON_THROW_ON_ERROR).'|'.json_encode($page->get('data'), JSON_THROW_ON_ERROR);
}

it('shows the same response for known, unknown, pending and ineligible staff, and mails only the eligible one', function () {
    Notification::fake();
    $eligible = staffMember();
    $pending = staffMember(['activated_at' => null]);
    $nonAdmin = staffMember(roles: []);
    $deleted = tap(staffMember())->delete();

    $responses = collect([$eligible->email, 'nobody@example.com', $pending->email, $nonAdmin->email, $deleted->email])
        ->map(function (string $email) {
            session()->forget('filament.notifications');

            return requestResetFor('lunar', $email);
        });

    expect($responses->unique())->toHaveCount(1);
    Notification::assertSentTo($eligible, PasswordReset::class);
    Notification::assertNotSentTo([$pending, $nonAdmin], PasswordReset::class);
    Notification::assertSentTimes(PasswordReset::class, 1);
});

it('shows the same response on the client panel for known and unknown emails, and mails nobody while it is closed', function () {
    Notification::fake();
    $user = User::factory()->create();

    $known = requestResetFor('portal', $user->email);
    session()->forget('filament.notifications');
    $unknown = requestResetFor('portal', 'nobody@example.com');

    expect($known)->toBe($unknown);
    Notification::assertNothingSent();
});

it('uses a separate staff broker and token table with 60-minute links', function () {
    expect(config('auth.passwords.staff'))->toMatchArray([
        'provider' => 'staff',
        'table' => 'staff_password_reset_tokens',
        'expire' => 60,
    ])->and(config('auth.passwords.users.expire'))->toBe(60);
});

it('resets an eligible staff password with one secret-free audit row', function () {
    fakeBreachCheck();
    $staff = staffMember();
    $token = Password::broker('staff')->createToken($staff);
    usePanel('lunar');
    $auditsBefore = DB::table('audits')->count();

    Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => $token])
        ->fillForm(['password' => NEW_PASSWORD, 'passwordConfirmation' => NEW_PASSWORD])
        ->call('resetPassword')
        ->assertHasNoFormErrors()
        ->assertRedirect('/admin/login');

    $staff->refresh();
    $audit = DB::table('audits')->where('event', 'password_reset')->sole();
    expect(Hash::check(NEW_PASSWORD, $staff->password))->toBeTrue()
        ->and(DB::table('audits')->count())->toBe($auditsBefore + 1)
        ->and($audit->auditable_type)->toBe('staff')
        ->and((int) $audit->auditable_id)->toBe($staff->id)
        ->and($audit->old_values.$audit->new_values)->not->toContain($staff->password)
        ->and($audit->old_values.$audit->new_values)->not->toContain(NEW_PASSWORD);
    $this->assertGuest('staff');
});

it('keeps the old password and token when the reset audit cannot be written', function () {
    fakeBreachCheck();
    $staff = staffMember();
    $oldHash = $staff->password;
    $token = Password::broker('staff')->createToken($staff);
    usePanel('lunar');
    Audit::creating(fn () => throw new RuntimeException('audit unavailable'));

    expect(fn () => Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => $token])
        ->fillForm(['password' => NEW_PASSWORD, 'passwordConfirmation' => NEW_PASSWORD])
        ->call('resetPassword'))->toThrow(RuntimeException::class, 'audit unavailable');

    expect($staff->fresh()->password)->toBe($oldHash)
        ->and(Password::broker('staff')->tokenExists($staff, $token))->toBeTrue();
});

it('refuses to reset a pending, roleless or deactivated staff password, even with a valid token', function (array $attributes, array $roles) {
    fakeBreachCheck();
    $staff = staffMember($attributes, roles: $roles);
    $oldHash = $staff->password;
    $token = Password::broker('staff')->createToken($staff);
    usePanel('lunar');

    Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => $token])
        ->fillForm(['password' => NEW_PASSWORD, 'passwordConfirmation' => NEW_PASSWORD])
        ->call('resetPassword')
        ->assertNoRedirect();

    expect($staff->fresh()->password)->toBe($oldHash)
        ->and(DB::table('audits')->where('event', 'password_reset')->count())->toBe(0);
})->with([
    'pending' => [['activated_at' => null], ['Order desk']],
    'no role' => [[], []],
    'deactivated' => [['deactivated_at' => now()], ['Order desk']],
]);

it('refuses short and breached passwords', function (string $password, bool $breached) {
    $breached
        ? Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(strtoupper(substr(sha1($password), 5)).':42')])
        : fakeBreachCheck();
    $staff = staffMember();
    $token = Password::broker('staff')->createToken($staff);
    usePanel('lunar');

    Livewire::test(ResetPassword::class, ['email' => $staff->email, 'token' => $token])
        ->fillForm(['password' => $password, 'passwordConfirmation' => $password])
        ->call('resetPassword')
        ->assertHasFormErrors(['password']);

    expect(Staff::findOrFail($staff->id)->password)->toBe($staff->password);
})->with([
    'shorter than 12' => ['elevenchars', false],
    'found in a breach' => [NEW_PASSWORD, true],
]);

it('queues reset links encrypted, so no token ever waits readable in the queue tables', function () {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    $staff = staffMember();

    requestResetFor('lunar', $staff->email);

    $job = DB::table('jobs')->first();
    expect(DB::table('jobs')->count())->toBe(1)
        ->and($job->payload)->not->toContain('signature')->not->toContain('token')->not->toContain($staff->email)
        ->and(json_decode($job->payload, true)['data']['command'])->toStartWith('eyJpdiI6'); // an encrypted payload
});
