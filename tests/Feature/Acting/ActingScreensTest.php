<?php

use App\Auth\ActingOnBehalf;
use App\Auth\TermsAcceptance;
use App\Filament\Staff\Pages\ActingSessionRecord;
use App\Filament\Staff\Pages\PersonRecord;
use App\Models\ActingSession;
use App\Models\Audit;
use App\Models\Scopes\ContractScope;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * Redesign R7 through the pages: the banner, ending, the person page and the session record. The
 * banner and the refused calls go through the real stack (a GET, then /livewire/update) because the
 * persistent panel middleware only runs there.
 */

/** The page's own Livewire component: the snapshot whose name holds $name, called as the browser would. */
function actingLivewireCall($test, string $html, string $name, string $method, array $updates = [], array $params = [], ?string $snapshot = null): TestResponse
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $all);
    preg_match('/name="csrf-token" content="([^"]+)"/', $html, $token);
    $snapshot ??= collect($all[1])->map(fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES))->first(fn (string $json): bool => str_contains($json, '"name":"'.$name.'"'));

    return $test->withHeaders(['X-Livewire' => 'true', 'X-CSRF-TOKEN' => $token[1]])->postJson('/livewire/update', [
        '_token' => $token[1],
        'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['path' => '', 'method' => $method, 'params' => $params]]]],
    ]);
}

beforeEach(function () {
    Notification::fake();
    $this->w = actingWorld();
});

describe('the banner', function () {
    it('shows on every client page, with End session and no way to dismiss it', function (string $path) {
        $w = $this->w;
        startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        $html = $this->get($path)->assertOk()->assertSee('data-acting-banner', false)->assertSee('End session')
            ->assertSee('You are acting as')->assertSee($w['staff']->first_name)->getContent();

        expect($html)->not->toContain('Dismiss')->and($html)->not->toContain('remember_web');
    })->with(['/', '/orders', '/returns', '/privacy', '/terms', '/my-details', '/cart']);

    it('is not shown when the person signs in on their own', function () {
        $w = $this->w;
        actAs($w['eastUser']);

        $this->get('/')->assertOk()->assertDontSee('data-acting-banner', false);
    });
});

describe('the client panel middleware on a Livewire update', function () {
    it('keeps the contract context for the component, which runs after the persistent middleware', function () {
        $w = $this->w;
        actAs($w['eastUser']);
        $html = $this->get('/terms')->assertOk()->getContent();

        actingLivewireCall($this, $html, 'app.filament.client.pages.accept-terms', 'accept')->assertOk();
    });
});

describe('ending through the pages', function () {
    it('ends with the banner button: back to the person’s record, staff still signed in, client signed out', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');
        $id = session()->getId();

        $this->post('/acting/stop')->assertRedirect(PersonRecord::getUrl(['contract' => $w['eastUser']->contract->slug, 'personId' => $w['eastUser']->id], panel: 'lunar'));

        expect(storedSession($session)->end_reason)->toBe('staff_ended')
            ->and(Auth::guard('web')->check())->toBeFalse()
            ->and(Auth::guard('staff')->check())->toBeTrue()
            ->and(session()->getId())->not->toBe($id);
        $this->get('/')->assertRedirect('/login');
    });

    it('ends after 30 minutes on the next page and the next Livewire call, and returns to the staff panel', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');
        $html = $this->get('/terms')->assertOk()->getContent();

        $this->travel(31)->minutes();

        actingLivewireCall($this, $html, 'app.filament.client.pages.accept-terms', 'accept')->assertForbidden();
        expect(storedSession($session)->end_reason)->toBe('expired')->and(Auth::guard('web')->check())->toBeFalse();
    });

    it('redirects a page request after the limit to the person’s record', function () {
        $w = $this->w;
        startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        $this->travel(31)->minutes();

        $this->get('/orders')->assertRedirect(PersonRecord::getUrl(['contract' => $w['eastUser']->contract->slug, 'personId' => $w['eastUser']->id], panel: 'lunar'));
    });

    it('treats signing out as ending the session', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        $this->post('/logout')->assertRedirect();

        expect(storedSession($session)->end_reason)->not->toBeNull()->and(Auth::guard('staff')->check())->toBeTrue();
    });

    it('shows the 5-minute warning data on the banner', function () {
        $w = $this->w;
        startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        $this->get('/')->assertSee('x-show="warning"', false)->assertSee('warnMs: 300000', false);
    });
});

describe('refused through the real stack while acting', function () {
    it('refuses accepting the terms through /livewire/update, and allows it when the person signs in on their own', function () {
        $w = $this->w;
        $user = User::query()->findOrFail($w['eastUser']->user_id);
        $user->forceFill(['terms_accepted_at' => null, 'terms_version' => null])->save();
        $start = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        $html = $this->get('/terms')->assertOk()->getContent();
        actingLivewireCall($this, $html, 'app.filament.client.pages.accept-terms', 'accept')->assertOk();

        expect($user->fresh()->terms_accepted_at)->toBeNull();

        app(ActingOnBehalf::class)->end($start, 'staff_ended');
        app(TermsAcceptance::class)->accept($user->fresh());
        expect($user->fresh()->terms_accepted_at)->not->toBeNull();
    });

    it('does not make staff accept terms for the person: the shop opens', function () {
        $w = $this->w;
        User::query()->whereKey($w['eastUser']->user_id)->update(['terms_accepted_at' => null, 'terms_version' => null]);
        startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        $this->get('/')->assertOk();
    });

    it('refuses the sign-in and authenticator pages while acting', function () {
        $w = $this->w;
        startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        $this->get('/multi-factor-authentication/set-up')->assertForbidden();
        expect(Audit::withoutGlobalScope(ContractScope::class)->where('event', 'acting_blocked')->count())->toBe(1);
    });

    it('refuses the client recycle bin while acting', function () {
        $w = $this->w;
        $w['owner']->forceFill(['can_restore' => true])->save();
        startActing($w['staff'], $w['owner']);
        Auth::shouldUse('web');

        $this->get('/recycle-bin')->assertForbidden();
    });
});

describe('the person page', function () {
    it('starts a session through the real /livewire/update with a reason and a fresh code', function () {
        $w = $this->w;
        $html = staffPersonPageHtml($w['staff'], $w['eastUser']);
        $page = 'app.filament.staff.pages.person-record';
        $snapshot = actingLivewireCall($this, $html, $page, 'mountAction', [], ['actOnBehalf'])->assertOk()->json('components.0.snapshot');

        $this->travel(30)->seconds();
        $done = actingLivewireCall($this, $html, $page, 'callMountedAction', ['mountedActions.0.data.reason' => 'Helping by phone: cannot sign in', 'mountedActions.0.data.code' => totp($w['staff'])], [], $snapshot);

        $done->assertOk();
        expect(ActingSession::withoutGlobalScope(ContractScope::class)->where('staff_id', $w['staff']->id)->whereNull('ended_at')->count())->toBe(1)
            ->and(Auth::guard('web')->id())->toBe($w['eastUser']->user_id);
    });

    it('refuses a crafted call from staff without the permission, and a wrong code', function () {
        $w = $this->w;
        $plain = staffWith(['ViewAny:Membership', 'ViewAny:Contract']);
        signedIn($plain);
        $component = Livewire::withQueryParams(['membership' => $w['eastUser']->id])->test(PersonRecord::class)->call('mountAction', 'actOnBehalf');

        expect($component->instance()->mountedActions)->toBe([])
            ->and(ActingSession::withoutGlobalScope(ContractScope::class)->count())->toBe(0);

        signedIn($w['staff']);
        Livewire::withQueryParams(['membership' => $w['eastUser']->id])->test(PersonRecord::class)
            ->callAction('actOnBehalf', ['reason' => 'Helping by phone: cannot sign in', 'code' => '000000']);

        expect(ActingSession::withoutGlobalScope(ContractScope::class)->count())->toBe(0);
    });

    it('lists the person’s acting sessions of the last 90 days', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        app(ActingOnBehalf::class)->end($session, 'staff_ended');

        $html = staffPersonPageHtml($w['staff'], $w['eastUser']);

        expect($html)->toContain('Acting on behalf')->and($html)->toContain(ActingSessionRecord::getUrl(['contract' => $session->contract->slug, 'sessionId' => $session->id]));
    });
});

describe('the session record', function () {
    it('shows who acted for whom, why, and what was recorded, including blocked attempts', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');
        $this->get('/multi-factor-authentication/set-up')->assertForbidden();
        app(ActingOnBehalf::class)->end($session, 'staff_ended');
        signedIn($w['staff']);
        app(ContractContext::class)->clear();

        $this->get('/admin/contracts/'.$session->contract->slug.'/people/acting/'.$session->id)->assertOk()
            ->assertSee('Priya Nair on behalf of')->assertSee('Helping by phone: cannot sign in')->assertSee('Blocked: not allowed while acting')
            ->assertSee('started acting as');
    });

    it('is a 404 for another contract’s session and a 403 without the people permission', function () {
        $w = $this->w;
        $other = clientWorld();
        $session = startActing($w['staff'], $w['eastUser']);
        $limited = limitedStaff(['ViewAny:Membership'], [$other['contract']]);
        $none = staffWith(['ViewAny:Contract']);

        signedIn($limited);
        app(ContractContext::class)->clear();
        $this->get('/admin/contracts/'.$session->contract->slug.'/people/acting/'.$session->id)->assertNotFound();
        signedIn($none);
        Livewire::withQueryParams(['session' => $session->id])->test(ActingSessionRecord::class)->assertForbidden();
    });
});
