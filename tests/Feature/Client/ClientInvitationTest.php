<?php

use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\Auth\TermsAcceptance;
use App\Enums\ContractStatus;
use App\Models\Membership;
use App\Models\User;
use App\Models\UserInvitation;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

const CLIENT_PASSWORD = 'a long and fresh passphrase';

beforeEach(function () {
    Notification::fake();
    fakeBreachCheck();
    $this->w = clientWorld();
    $this->invitations = app(ClientInvitations::class);
});

/** Invites a new person as the east branch admin and returns [membership, link]. */
function inviteAnn(): array
{
    $w = test()->w;
    actAs($w['eastAdmin']);
    $m = test()->invitations->inviteNew('Ann', 'ann@example.test', $w['east']->id, $w['userRole']->id, $w['eastAdmin']);
    $url = null;
    Notification::assertSentTo(User::find($m->user_id), ClientInvited::class, function (ClientInvited $mail) use (&$url) {
        $url = $mail->url;

        return true;
    });

    return [$m, $url];
}

function guest(): void
{
    auth('web')->logout();
    app(ContractContext::class)->clear();
}

it('invites a person, who sets a password once and is then activated', function () {
    [$m, $url] = inviteAnn();
    guest();

    $this->get($url)->assertOk()->assertSee('password', false);
    $this->post($url, ['password' => CLIENT_PASSWORD, 'password_confirmation' => CLIENT_PASSWORD, 'terms' => '1', 'terms_version' => TermsAcceptance::VERSION])->assertRedirect('/login');

    $user = User::find($m->user_id);
    expect($user->activated_at)->not->toBeNull()
        ->and(Hash::check(CLIENT_PASSWORD, $user->password))->toBeTrue();

    $this->get($url)->assertNotFound();
    $this->post($url, ['password' => 'another long passphrase', 'password_confirmation' => 'another long passphrase', 'terms' => '1'])->assertNotFound();
});

it('refuses a tampered link or one pointed at another contract', function () {
    [, $url] = inviteAnn();
    $other = clientWorld();
    guest();

    $this->get($url.'x')->assertNotFound();
    $this->get(str_replace('/invitation/'.$this->w['contract']->id.'/', '/invitation/'.$other['contract']->id.'/', $url))->assertNotFound();
});

it('refuses links for an ended or archived contract', function (ContractStatus $status) {
    [, $url] = inviteAnn();
    $this->w['contract']->forceFill(['status' => $status])->save();
    guest();

    $this->get($url)->assertNotFound();
})->with([ContractStatus::Ended, ContractStatus::Archived]);

it('offers a new link from an expired one, to the email on file only, limited per hour', function () {
    [$m, $url] = inviteAnn();
    guest();
    $this->travel(UserInvitation::LIFETIME_HOURS + 1)->hours();

    $this->get($url)->assertOk()->assertSee('new link', false);
    Notification::fake();
    $resend = app('url')->signedRoute('client-invitation.resend', ['contract' => $m->contract_id, 'token' => last(explode('/', parse_url($url, PHP_URL_PATH)))]);
    $this->post($resend)->assertOk();
    Notification::assertSentToTimes(User::find($m->user_id), ClientInvited::class, 1);
});

it('lets an admin resend only to pending people they can see', function () {
    [$m] = inviteAnn();
    $w = $this->w;

    actAs($w['eastAdmin']);
    $this->invitations->resend(Membership::find($m->id), $w['eastAdmin']);
    expect(UserInvitation::query()->where('membership_id', $m->id)->whereNotNull('revoked_at')->count())->toBe(1);

    expect(fn () => $this->invitations->resend($w['eastUser'], $w['eastAdmin']))->toThrow(ClientAccessRefused::class);

    actAs($w['westAdmin']);
    expect(fn () => $this->invitations->resend(Membership::find($m->id), $w['westAdmin']))->toThrow(AuthorizationException::class);

    actAs($w['eastUser']);
    expect(fn () => $this->invitations->inviteNew('Bo', 'bo@example.test', $w['east']->id, $w['userRole']->id, $w['eastUser']))->toThrow(AuthorizationException::class);
});

it('checks for an existing main admin after the contract and account locks, and takes no membership row lock after them (ClientAccess locks membership first)', function () {
    $w = $this->w;
    $w['owner']->forceFill(['deactivated_at' => now()])->save();
    guest();
    $allowed = signedIn(staffWith(['Create:Membership']));
    $this->invitations->inviteMainAdmin($w['contract'], 'Olga', 'olga@example.test', $w['main']->id, $allowed);
    app(ContractContext::class)->set($w['contract']);
    $steps = [];
    DB::listen(function ($query) use (&$steps): void {
        if (preg_match('/from "(contracts|accounts|contract_user)".* for (no key )?update/', $query->sql, $m) === 1 && ! str_contains($query->sql, '"is_main_admin"')) {
            $steps[] = $m[1].' lock';
        } elseif (str_contains($query->sql, '"is_main_admin"')) {
            // A plain existence check: the contract lock already serialises invitations, so no row lock here.
            $steps[] = str_contains($query->sql, ' for ') ? 'main admin check with row lock' : 'main admin check';
        }
    });

    expect(fn () => $this->invitations->inviteMainAdmin($w['contract'], 'Pat', 'pat@example.test', $w['main']->id, $allowed))->toThrow(ClientAccessRefused::class, 'already has a main admin')
        ->and($steps)->toBe(['contracts lock', 'accounts lock', 'main admin check']);
});

it('lets staff with the permission invite one main admin per contract', function () {
    $w = $this->w;
    $contract = $w['contract'];
    $w['owner']->forceFill(['deactivated_at' => now()])->save();
    guest();
    $allowed = signedIn(staffWith(['Create:Membership']));
    $m = $this->invitations->inviteMainAdmin($contract, 'Olga', 'olga@example.test', $w['main']->id, $allowed);
    app(ContractContext::class)->set($contract);
    expect(Membership::find($m->id)->is_main_admin)->toBeTrue();

    expect(fn () => $this->invitations->inviteMainAdmin($contract, 'Pat', 'pat@example.test', $w['main']->id, $allowed))->toThrow(ClientAccessRefused::class, 'already has a main admin');

    $refused = signedIn(staffWith(['ViewAny:Staff']));
    expect(fn () => $this->invitations->inviteMainAdmin($contract, 'Quin', 'quin@example.test', $w['main']->id, $refused))->toThrow(AuthorizationException::class);
});

it('refuses a main admin invitation into another contract’s account', function () {
    $a = $this->w;
    $b = clientWorld();
    $b['owner']->forceFill(['deactivated_at' => now()])->save();
    guest();

    $staff = signedIn(staffWith(['Create:Membership']));
    expect(fn () => $this->invitations->inviteMainAdmin($b['contract'], 'Ray', 'ray@example.test', $a['main']->id, $staff))->toThrow(ClientAccessRefused::class);
});
