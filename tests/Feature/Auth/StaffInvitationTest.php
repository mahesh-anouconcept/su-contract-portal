<?php

use App\Auth\Notifications\StaffInvited;
use App\Auth\StaffInvitations;
use App\Filament\Auth\Login;
use App\Models\StaffInvitation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Lunar\Admin\Models\Staff;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

const INVITE_PASSWORD = 'a long and fresh passphrase';

beforeEach(function () {
    Notification::fake();
    fakeBreachCheck();
    $this->admin = staffMember(roles: ['super_admin']);
    $this->invitee = staffMember(['activated_at' => null], mfa: false);
    $this->invitations = app(StaffInvitations::class);
});

/** Invites the staff member and returns the link from the email. */
function inviteLink(Staff $invitee, Staff $by): string
{
    asStaff($by, fn () => app(StaffInvitations::class)->invite($invitee, $by));

    $url = null;
    Notification::assertSentTo($invitee, StaffInvited::class, function (StaffInvited $mail) use (&$url) {
        $url = $mail->url;

        return true;
    });

    return (string) $url;
}

function invitationPath(string $url): string
{
    return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
}

function acceptInvitation(string $url, string $password = INVITE_PASSWORD): TestResponse
{
    return test()->post(invitationPath($url), ['password' => $password, 'password_confirmation' => $password]);
}

it('issues a 72-hour link, storing only the token hash, and audits it without the hash', function () {
    $this->freezeSecond();
    $url = inviteLink($this->invitee, $this->admin);
    $invitation = StaffInvitation::query()->sole();
    $token = basename((string) parse_url($url, PHP_URL_PATH));

    expect($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and(DB::table('staff_invitations')->where('token_hash', $token)->exists())->toBeFalse()
        ->and($invitation->expires_at->equalTo(now()->addHours(72)))->toBeTrue()
        ->and($invitation->created_by)->toBe($this->admin->id)
        ->and(strlen($token))->toBe(80);

    $audit = DB::table('audits')->where('auditable_type', $invitation->getMorphClass())->sole();
    expect($audit->event)->toBe('created')
        ->and($audit->new_values)->not->toContain($invitation->token_hash)
        ->and($audit->new_values)->not->toContain($token);
});

it('lets only active staff with MFA and the invite permission invite', function (Closure $makeCaller) {
    $caller = $makeCaller();
    expect(fn () => asStaff($caller, fn () => $this->invitations->invite($this->invitee, $caller)))->toThrow(AuthorizationException::class);
    expect(StaffInvitation::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'no role' => [fn () => staffMember(roles: [])],
    'a role without the invite permission' => [fn () => staffMember()],
    'super admin without MFA' => [fn () => staffMember(mfa: false, roles: ['super_admin'])],
    'pending super admin' => [fn () => staffMember(['activated_at' => null], roles: ['super_admin'])],
    'deactivated super admin' => [fn () => staffMember(['deactivated_at' => now()], roles: ['super_admin'])],
]);

it('refuses to invite staff who are already active', function () {
    $active = staffMember();
    expect(fn () => asStaff($this->admin, fn () => $this->invitations->invite($active, $this->admin)))->toThrow(LogicException::class);
});

it('keeps one active invitation per invitee: a new one revokes the old, and the database refuses a second', function () {
    $first = inviteLink($this->invitee, $this->admin);
    Notification::fake();
    $second = inviteLink($this->invitee, $this->admin);

    expect(StaffInvitation::query()->whereNull('revoked_at')->whereNull('used_at')->count())->toBe(1);
    $this->get(invitationPath($first))->assertNotFound();
    $this->get(invitationPath($second))->assertOk();

    expect(fn () => DB::table('staff_invitations')->insert([
        'staff_id' => $this->invitee->id, 'token_hash' => hash('sha256', 'x'), 'expires_at' => now()->addDay(),
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(UniqueConstraintViolationException::class);
});

/** The page is the same for every bad link; only the per-request security nonce differs. */
function withoutNonces(string $html): string
{
    return (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', $html);
}

it('accepts a valid link: sets the password, activates the account, marks the link used, and does not sign in', function () {
    $url = inviteLink($this->invitee, $this->admin);

    $this->get(invitationPath($url))->assertOk()->assertSee('Set your password')
        ->assertSee('/build/assets/theme-', false)->assertSee('images/brand/logo.png')->assertSee('fi-simple-page');
    acceptInvitation($url)->assertRedirect('/admin/login');

    $this->invitee->refresh();
    expect(Hash::check(INVITE_PASSWORD, $this->invitee->password))->toBeTrue()
        ->and($this->invitee->activated_at)->not->toBeNull()
        ->and(StaffInvitation::query()->sole()->used_at)->not->toBeNull()
        ->and(DB::table('audits')->where('event', 'staff_activated')->where('auditable_id', $this->invitee->id)->count())->toBe(1);
    $this->assertGuest('staff');
});

it('then requires MFA setup at sign-in', function () {
    acceptInvitation(inviteLink($this->invitee, $this->admin));

    usePanel('lunar');
    Livewire\Livewire::test(Login::class)
        ->fillForm(['email' => $this->invitee->email, 'password' => INVITE_PASSWORD])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    $this->get('/admin')->assertRedirect('/admin/multi-factor-authentication/set-up');
});

it('refuses weak, breached and unconfirmed passwords on acceptance', function () {
    $url = inviteLink($this->invitee, $this->admin);

    acceptInvitation($url, 'elevenchars')->assertSessionHasErrors('password');
    $this->post(invitationPath($url), ['password' => INVITE_PASSWORD, 'password_confirmation' => 'different'])
        ->assertSessionHasErrors('password');

    expect($this->invitee->fresh()->activated_at)->toBeNull();
});

it('shows the same "not valid" page for a used, revoked, tampered or unknown link', function () {
    $used = inviteLink($this->invitee, $this->admin);
    acceptInvitation($used);

    $other = staffMember(['activated_at' => null], mfa: false);
    $revoked = inviteLink($other, $this->admin);
    asStaff($this->admin, fn () => $this->invitations->revoke($other, $this->admin));

    $third = staffMember(['activated_at' => null], mfa: false);
    $valid = inviteLink($third, $this->admin);
    $tampered = str_replace('signature=', 'signature=0', $valid);
    $unknown = str_replace(basename((string) parse_url($valid, PHP_URL_PATH)), str_repeat('f', 80), $valid);

    $pages = collect([$used, $revoked, $tampered, $unknown])->map(function (string $url) {
        $get = $this->get(invitationPath($url))->assertNotFound()->assertSee('This link is not valid');
        $post = acceptInvitation($url)->assertNotFound();

        return [withoutNonces($get->getContent()), withoutNonces($post->getContent())];
    })->flatten();

    expect($pages->unique())->toHaveCount(1)
        ->and($third->fresh()->activated_at)->toBeNull()
        ->and($other->fresh()->activated_at)->toBeNull();
});

it('refuses acceptance after 72 hours and offers a new link instead', function () {
    $url = inviteLink($this->invitee, $this->admin);
    $this->travel(73)->hours();

    $this->get(invitationPath($url))->assertOk()->assertSee('This link has expired');
    acceptInvitation($url)->assertOk()->assertSee('This link has expired');

    expect($this->invitee->fresh()->activated_at)->toBeNull();
});

it('lets the current expired link send a new one to the email on file, revoking the old', function () {
    $url = inviteLink($this->invitee, $this->admin);
    $this->travel(73)->hours();
    Notification::fake();

    $this->post(route('staff-invitation.resend', ['token' => basename((string) parse_url($url, PHP_URL_PATH))]))
        ->assertNotFound(); // unsigned

    $resendUrl = $this->get(invitationPath($url))->viewData('resendUrl');
    $this->post(invitationPath($resendUrl), ['email' => 'attacker@example.com'])->assertOk()->assertSee('new link');

    Notification::assertSentTo($this->invitee, StaffInvited::class);
    Notification::assertSentTimes(StaffInvited::class, 1);
    $this->get(invitationPath($url))->assertNotFound();
    expect(StaffInvitation::query()->whereNull('revoked_at')->whereNull('used_at')->count())->toBe(1);
});

it('refuses a 4th self-service resend within the hour, with the same response', function () {
    $url = inviteLink($this->invitee, $this->admin);
    $responses = [];

    foreach (range(1, 4) as $attempt) {
        // Expire the current link without moving the clock past the hourly window.
        StaffInvitation::query()->whereNull('revoked_at')->whereNull('used_at')->sole()
            ->forceFill(['expires_at' => now()->subMinute()])->save();
        Notification::fake();

        $resendUrl = $this->get(invitationPath($url))->assertOk()->viewData('resendUrl');
        $responses[] = withoutNonces($this->post(invitationPath($resendUrl))->assertOk()->getContent());

        if ($attempt <= 3) {
            Notification::assertSentTo($this->invitee, StaffInvited::class, function (StaffInvited $mail) use (&$url) {
                $url = $mail->url;

                return true;
            });
        } else {
            Notification::assertNothingSent();
        }
    }

    expect(array_unique($responses))->toHaveCount(1)
        ->and(StaffInvitation::query()->count())->toBe(4);
});

it('never lets an old or revoked link resend, or revoke the newer link', function () {
    $old = inviteLink($this->invitee, $this->admin);
    $this->travel(73)->hours();
    $resendFromOld = $this->get(invitationPath($old))->viewData('resendUrl');

    Notification::fake();
    $current = inviteLink($this->invitee, $this->admin);
    Notification::fake();

    $this->post(invitationPath($resendFromOld))->assertNotFound()->assertSee('This link is not valid');

    Notification::assertNothingSent();
    $this->get(invitationPath($current))->assertOk();
});

it('refuses resend from a link that has not expired', function () {
    $url = inviteLink($this->invitee, $this->admin);
    $token = basename((string) parse_url($url, PHP_URL_PATH));
    Notification::fake();

    $this->post(invitationPath(URL::signedRoute('staff-invitation.resend', ['token' => $token])))
        ->assertNotFound();

    Notification::assertNothingSent();
    $this->get(invitationPath($url))->assertOk();
});

it('lets an admin revoke a pending invitation, audited', function () {
    $url = inviteLink($this->invitee, $this->admin);

    $noRole = staffMember(roles: []);
    expect(fn () => asStaff($noRole, fn () => $this->invitations->revoke($this->invitee, $noRole)))
        ->toThrow(AuthorizationException::class);

    asStaff($this->admin, fn () => $this->invitations->revoke($this->invitee, $this->admin));

    $this->get(invitationPath($url))->assertNotFound();
    $audit = DB::table('audits')->where('auditable_type', (new StaffInvitation)->getMorphClass())->where('event', 'updated')->sole();
    expect(json_decode($audit->new_values, true))->toHaveKey('revoked_at');
});

it('records no audit actor for the guest invitation flows, even with a client signed in on the browser', function () {
    $url = inviteLink($this->invitee, $this->admin);
    $this->actingAs(User::factory()->create(), 'web');
    Auth::shouldUse('web');
    $auditsBefore = DB::table('audits')->max('id');

    acceptInvitation($url)->assertRedirect('/admin/login');

    $rows = DB::table('audits')->where('id', '>', $auditsBefore)->get();
    expect($rows)->not->toBeEmpty()
        ->and($rows->pluck('user_id')->filter()->all())->toBe([])
        ->and($rows->pluck('user_type')->filter()->all())->toBe([])
        ->and($this->invitee->fresh()->remember_token)->toBeNull();
});

it('records no audit actor for a self-service resend with a client signed in', function () {
    $url = inviteLink($this->invitee, $this->admin);
    $this->travel(73)->hours();
    $this->actingAs(User::factory()->create(), 'web');
    $auditsBefore = DB::table('audits')->max('id');

    $resendUrl = $this->get(invitationPath($url))->viewData('resendUrl');
    $this->post(invitationPath($resendUrl))->assertOk();

    $rows = DB::table('audits')->where('id', '>', $auditsBefore)->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('user_id')->filter()->all())->toBe([]);
});

/** Every mail send fails, as when the mail server is down. */
function breakMail(): void
{
    Notification::swap(new ChannelManager(app()));
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');
    Mail::clearResolvedInstances();

    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new RuntimeException('mail server down');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });
    config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);
}

it('keeps the old link working when the invitation email cannot be sent', function () {
    $old = inviteLink($this->invitee, $this->admin);
    breakMail();

    expect(fn () => asStaff($this->admin, fn () => $this->invitations->invite($this->invitee, $this->admin)))->toThrow(RuntimeException::class, 'mail server down');

    expect(StaffInvitation::query()->count())->toBe(1);
    $this->get(invitationPath($old))->assertOk();
});

it('keeps the expired link able to resend when the new email cannot be sent', function () {
    $old = inviteLink($this->invitee, $this->admin);
    $this->travel(73)->hours();
    breakMail();

    $resendUrl = $this->get(invitationPath($old))->viewData('resendUrl');
    expect(fn () => $this->withoutExceptionHandling()->post(invitationPath($resendUrl)))
        ->toThrow(RuntimeException::class, 'mail server down');

    expect(StaffInvitation::query()->count())->toBe(1);
    $this->get(invitationPath($old))->assertOk()->assertSee('This link has expired');
});
