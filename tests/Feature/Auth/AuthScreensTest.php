<?php

use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\Auth\TermsAcceptance;
use App\Branding\SignInBrand;
use App\Enums\ContractStatus;
use App\Filament\Auth\ResetPassword;
use App\Models\Account;
use App\Models\BusinessDetails;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\User;
use App\Models\UserInvitation;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/** A live contract with a brand and a current sign-in key, written directly (the branding service has its own tests). */
function brandedContract(string $name, string $primary): Contract
{
    BusinessDetails::query()->exists() ?: businessDetails(['phone' => '1300 555 018']);

    return Contract::factory()->create([
        'name' => $name.' Legal Name',
        'client_name' => $name,
        'brand_name' => $name,
        'brand_primary' => $primary,
        'entry_key' => substr(hash('sha256', $name), 0, 24),
        'status' => ContractStatus::Live,
    ]);
}

/** The page, then the browser's own request to /livewire/update, as the sign-in tests do. */
function loginPage($test, string $path): array
{
    $html = $test->get($path)->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $snapshot);
    preg_match('/name="csrf-token" content="([^"]+)"/', $html, $token);

    return [html_entity_decode($snapshot[1], ENT_QUOTES), $token[1]];
}

function submitToLivewire($test, string $snapshot, string $token, array $updates): TestResponse
{
    return $test->withHeaders(['X-Livewire' => 'true', 'X-CSRF-TOKEN' => $token])->postJson('/livewire/update', [
        '_token' => $token,
        'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]]]],
    ]);
}

beforeEach(function () {
    RateLimiter::clear('x');
    $this->a = brandedContract('Alpha Uniforms', '#1F3A8A');
    $this->b = brandedContract('Bravo Uniforms', '#7F1D1D');
});

describe('staff screens', function () {
    it('shows the staff sign-in, forgot-password and set-up pages with the Southern Uniforms brand', function () {
        $this->get('/admin')->assertOk()->assertSee('Southern Uniforms')->assertSee('Contract portal · Staff')->assertSee('Work email')
            ->assertSee('Next, we ask for a 6-digit code from your authenticator app.')->assertDontSee('Alpha Uniforms');

        $this->get('/admin/password-reset/request')->assertOk()->assertSee('Reset your password')
            ->assertSee('The link works for 60 minutes and only once.')
            ->assertSee('We show the same message whether or not the email has an account')->assertSee('Contract portal · Staff');

        $this->actingAs(staffMember(mfa: false), 'staff');
        $this->get('/admin/multi-factor-authentication/set-up')->assertOk()->assertSee('Set up your authenticator app')
            ->assertSee('Secure your account')->assertSee('It protects client orders, prices and payments.');
    });

    it('asks for the six-digit code after the password, through /livewire/update', function () {
        $staff = staffMember();
        [$snapshot, $token] = loginPage($this, '/admin');

        $step = submitToLivewire($this, $snapshot, $token, ['data.email' => $staff->email, 'data.password' => 'correct horse battery staple'])->assertOk();
        $html = $step->json('components.0.effects.html');

        expect($html)->toContain('Enter your 6-digit code')->toContain('Open your authenticator app and enter the code for Southern Uniforms ('.$staff->email.').')
            ->toContain('fi-one-time-code-input');
        $this->assertGuest('staff');

        submitToLivewire($this, $step->json('components.0.snapshot'), $token, ['data.multiFactor.app.code' => totp($staff)])->assertOk();
        $this->assertAuthenticated('staff');
    });
});

describe('signed-out page', function () {
    it('shows no data and links back to sign-in, on both panels', function () {
        $this->get('/admin/signed-out')->assertOk()->assertSee('You were signed out')->assertSee('Sign in again')->assertSee('Contract portal · Staff')
            ->assertSee('href="'.url('/admin').'"', false)->assertDontSee('Alpha Uniforms');
        $this->get('/signed-out')->assertOk()->assertSee('You were signed out')->assertSee('Run by Southern Uniforms')->assertSee('href="'.url('/login').'"', false)
            ->assertDontSee('Alpha Uniforms');
    });

    it('sends a signed-out person there after the logout request', function () {
        $this->actingAs(staffMember(mfa: false), 'staff');
        $this->post('/admin/logout')->assertRedirect(url('/admin/signed-out'));

        $this->actingAs(clientWorld()['eastUser']->user, 'web');
        $this->post('/logout')->assertRedirect(url('/signed-out'));
    });
});

describe('client screens', function () {
    it('shows the Southern Uniforms brand panel to a visitor with no signed address', function () {
        $this->get('/login')->assertOk()->assertSee('data-test="auth-brand-panel"', false)->assertSee('Welcome to your uniform portal')
            ->assertSee('Order within your allowance')->assertSee('Use your work email.')->assertSee('Work email')
            ->assertSee('First time here? Ask your uniform admin for an invite.')
            ->assertSee('Run by Southern Uniforms')->assertDontSee('Alpha Uniforms')->assertDontSee('Bravo Uniforms')->assertDontSee('1300 555 018')
            ->assertDontSee('Contract portal · Staff');
    });

    it('brands the panel, name, colour and help only for a valid signed address', function () {
        $this->get(SignInBrand::signInUrl($this->a));

        $this->get('/login')->assertOk()->assertSee('Alpha Uniforms')->assertSee('Use your Alpha Uniforms work email.')->assertSee('--su-split-bg: #1F3A8A', false)
            ->assertSee('Run by Southern Uniforms for Alpha Uniforms · Help: 1300 555 018')->assertDontSee('Bravo Uniforms')->assertDontSee('#7F1D1D');
    });

    it('does not brand the page for a guessed, unsigned or swapped address', function (string $kind) {
        $url = match ($kind) {
            'unsigned' => '/c/'.$this->a->entry_key.'/login',
            'swapped' => str_replace($this->a->entry_key, $this->b->entry_key, SignInBrand::signInUrl($this->a)),
            'unknown' => URL::signedRoute('brand.signin', ['entryKey' => str_repeat('z', 24)]),
        };
        $this->get($url);

        $this->get('/login')->assertOk()->assertDontSee('Alpha Uniforms')->assertDontSee('Bravo Uniforms')->assertDontSee('#1F3A8A', false)->assertDontSee('#7F1D1D', false)
            ->assertSee('Run by Southern Uniforms');
    })->with(['unsigned', 'swapped', 'unknown']);

    it('shows initials for a brand with no logo, and escapes a hostile brand name', function () {
        $this->a->forceFill(['client_name' => '<b>Evil</b> & Co'])->save();
        $this->get(SignInBrand::signInUrl($this->a));

        $html = $this->get('/login')->assertOk()->getContent();
        expect($html)->toContain('&lt;b&gt;Evil&lt;/b&gt; &amp; Co')->not->toContain('<b>Evil</b>');
    });

    it('shows the forgot-password page, branded, with the same-message note', function () {
        $this->get(SignInBrand::signInUrl($this->a));

        $this->get('/password-reset/request')->assertOk()->assertSee('Reset your password')->assertSee('Alpha Uniforms')
            ->assertSee('We show the same message whether or not the email has an account');
    });

    it('shows the choose-a-new-password page with the escaped address from the signed link', function () {
        usePanel('portal');
        Livewire::withQueryParams([])->test(ResetPassword::class, ['email' => '<i>x</i>@example.test', 'token' => 'x'])
            ->assertSee('Choose a new password')->assertSee('For &lt;i&gt;x&lt;/i&gt;@example.test', false)->assertDontSee('<i>x</i>', false);
    });

    it('asks a client for the code after the password, through /livewire/update, naming the contract', function () {
        $member = inContract($this->a, fn () => clientMember(Account::factory()->create(), ClientRole::factory()->create(['level' => 10])));
        $user = User::query()->findOrFail($member->user_id);
        $user->forceFill(['password' => 'correct horse battery staple'])->save();
        app(ContractContext::class)->clear();

        $this->get(SignInBrand::signInUrl($this->a));
        [$snapshot, $token] = loginPage($this, '/login');

        $step = submitToLivewire($this, $snapshot, $token, ['data.email' => $user->email, 'data.password' => 'correct horse battery staple'])->assertOk();
        $html = $step->json('components.0.effects.html');
        expect($html)->toContain('Enter your 6-digit code')->toContain('Open your authenticator app and enter the code for Alpha Uniforms.')
            ->toContain('Lost your phone?');
        $this->assertGuest('web');

        submitToLivewire($this, $step->json('components.0.snapshot'), $token, ['data.multiFactor.app.code' => totp($user)])->assertOk();
        $this->assertAuthenticated('web');
    });

    it('refuses a wrong client password through /livewire/update with the generic error and no code step', function () {
        $user = User::factory()->create(['password' => 'correct horse battery staple']);
        [$snapshot, $token] = loginPage($this, '/login');

        $response = submitToLivewire($this, $snapshot, $token, ['data.email' => $user->email, 'data.password' => 'not it'])->assertOk();

        expect($response->json('components.0.effects.html'))->not->toContain('Enter your 6-digit code');
        $this->assertGuest('web');
    });
});

describe('invitation pages', function () {
    beforeEach(function () {
        Notification::fake();
        fakeBreachCheck();
        $this->staff = signedIn(staffWith(['ViewAny:Contract', 'Create:Membership', 'ViewAny:Membership', 'ViewAny:Account', 'Update:Account', 'Create:Account']));
    });

    /** Invites a main admin to a published, branded contract and returns the link from the email. */
    function inviteLinkForAlpha(): string
    {
        $world = clientWorld(clientName: 'Alpha Uniforms');
        $world['contract']->forceFill(['client_name' => 'Alpha Uniforms', 'brand_name' => 'Alpha Uniforms', 'brand_primary' => '#1F3A8A', 'status' => ContractStatus::Live])->save();
        $membership = app(ClientInvitations::class)->inviteNewByStaff($world['contract'], 'Ada Admin', 'ada@example.test', $world['east']->id, inContract($world['contract'], fn () => ClientRole::factory()->create(['level' => 10]))->id, test()->staff, true);
        $url = null;
        Notification::assertSentTo(User::query()->find($membership->user_id), ClientInvited::class, function (ClientInvited $mail) use (&$url) {
            $url = $mail->url;

            return true;
        });
        auth('staff')->logout();
        app(ContractContext::class)->clear();

        return (string) $url;
    }

    it('shows the accept page beside the contract brand with the expiry date, and never another contract’s brand', function () {
        $url = inviteLinkForAlpha();

        $this->get($url)->assertOk()->assertSee('data-test="auth-brand-panel"', false)->assertSee('Alpha Uniforms')->assertSee('You’re invited')->assertSee('Set up your account')->assertSee('Create account')
            ->assertSee('This invite expires on '.now()->addHours(72)->timezone('Australia/Sydney')->format('d/m/Y'))
            ->assertDontSee('Bravo Uniforms');
    });

    it('names who invited the person, shows their own email read-only and asks for the terms', function () {
        $url = inviteLinkForAlpha();

        $this->get($url)->assertOk()->assertSee('data-test="invite-inviter"', false)->assertSee('Southern Uniforms invited you')
            ->assertSee('ada@example.test')->assertSee('I agree to the portal terms and privacy notice')->assertSee('data-test="password-strength"', false);
    });

    it('refuses the account without the terms tick, and records the acceptance when ticked', function () {
        $url = inviteLinkForAlpha();
        $body = ['password' => 'a long passphrase for ada', 'password_confirmation' => 'a long passphrase for ada'];

        $this->post($url, $body)->assertSessionHasErrors('terms');
        expect(User::query()->where('email', 'ada@example.test')->value('activated_at'))->toBeNull();

        $this->post($url, [...$body, 'terms' => '1', 'terms_version' => TermsAcceptance::VERSION])->assertRedirect('/login');
        $user = User::query()->where('email', 'ada@example.test')->firstOrFail();
        expect($user->activated_at)->not->toBeNull()->and($user->terms_accepted_at)->not->toBeNull()->and($user->terms_version)->toBe(TermsAcceptance::VERSION);
    });

    it('shows the terms and privacy text and their version on the page, and records that version', function () {
        $url = inviteLinkForAlpha();

        $this->get($url)->assertOk()->assertSee('data-test="invite-terms-text"', false)->assertSee('Using this portal')->assertSee('Orders and payment')
            ->assertSee('data-test="invite-privacy-text"', false)->assertSee('What we keep')->assertSee('Who can see it')
            ->assertSee('Version '.TermsAcceptance::VERSION)->assertSee('name="terms_version" value="'.TermsAcceptance::VERSION.'"', false);

        $this->post($url, ['password' => 'a long passphrase for ada', 'password_confirmation' => 'a long passphrase for ada', 'terms' => '1', 'terms_version' => TermsAcceptance::VERSION])->assertRedirect('/login');
        expect(User::query()->where('email', 'ada@example.test')->value('terms_version'))->toBe(TermsAcceptance::VERSION);
    });

    it('refuses the account when the terms version sent is missing or is not the current one', function () {
        $url = inviteLinkForAlpha();
        $body = ['password' => 'a long passphrase for ada', 'password_confirmation' => 'a long passphrase for ada', 'terms' => '1'];

        $this->post($url, $body)->assertSessionHasErrors('terms_version');
        $this->post($url, [...$body, 'terms_version' => '2020-01'])->assertSessionHasErrors('terms_version');
        expect(User::query()->where('email', 'ada@example.test')->value('activated_at'))->toBeNull();
    });

    it('shows used, revoked and held links on the plain page with no contract name, logo or colour', function (string $state) {
        $url = inviteLinkForAlpha();
        preg_match('#/invitation/(\d+)/#', $url, $found);
        $contract = Contract::query()->findOrFail((int) $found[1]);
        $invitation = inContract($contract, fn () => UserInvitation::query()->latest('id')->firstOrFail());
        inContract($contract, fn () => $invitation->forceFill(match ($state) {
            'used' => ['used_at' => now()],
            'revoked' => ['revoked_at' => now()],
            'held' => ['held_until_publish' => true],
        })->save());

        $this->get($url)->assertNotFound()->assertSee('This link is not valid')->assertSee('Run by Southern Uniforms')
            ->assertDontSee('Alpha Uniforms')->assertDontSee('#1F3A8A', false)->assertDontSee('Contract logo', false)->assertDontSee('Alpha', false);
    })->with(['used', 'revoked', 'held']);

    it('shows the expired page branded, with the ask-for-a-new-link button', function () {
        $url = inviteLinkForAlpha();
        $this->travel(80)->hours();

        $this->get($url)->assertOk()->assertSee('This invite link has expired')->assertSee('Send me a new invite')->assertSee('Alpha Uniforms');
    });

    it('shows a bad or tampered link on the plain Southern Uniforms page with no contract named', function () {
        $url = inviteLinkForAlpha();

        $this->get($url.'0')->assertNotFound()->assertSee('This link is not valid')->assertSee('Run by Southern Uniforms')
            ->assertDontSee('Alpha Uniforms')->assertDontSee('Bravo Uniforms')->assertDontSee('#1F3A8A', false);
    });

    it('keeps the staff invitation page a single card under the Southern Uniforms brand', function () {
        $this->get('/admin/invitation/'.str_repeat('a', 40))->assertNotFound()->assertSee('This link is not valid')->assertSee('Contract portal · Staff')
            ->assertDontSee('data-test="auth-brand-panel"', false);
    });
});
