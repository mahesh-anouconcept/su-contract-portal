<?php

/** Both panels end a session after 30 idle minutes or 12 hours in all, however active the person is. */
function secSignInTo(string $panel): void
{
    if ($panel === 'lunar') {
        signedIn(staffMember());

        return;
    }

    actAs(clientWorld()['owner']);
}

function secPanelHome(string $panel): string
{
    return $panel === 'lunar' ? '/admin/dashboard' : '/';
}

function secLoginOf(string $panel): string
{
    return $panel === 'lunar' ? '/admin' : '/login';
}

it('ships with 30 idle minutes and 12 absolute hours', function () {
    $example = (string) file_get_contents(base_path('.env.example'));

    expect($example)->toContain("\nSESSION_LIFETIME=30\n")->toContain("\nSESSION_ABSOLUTE_LIFETIME=720\n")
        ->and(config('session.absolute_lifetime'))->toBe(720)
        ->and((string) file_get_contents(config_path('session.php')))
        ->toContain("env('SESSION_ENCRYPT', true)")->toContain("env('SESSION_SECURE_COOKIE', true)")->toContain("'__Host-'");
});

it('keeps a session that stays active, and ends it after 30 idle minutes', function (string $panel) {
    config(['session.lifetime' => 30]);
    secSignInTo($panel);

    $this->get(secPanelHome($panel))->assertSuccessful();

    $this->travel(20)->minutes();
    $this->get(secPanelHome($panel))->assertSuccessful(); // activity restarts the idle clock

    $this->travel(20)->minutes();
    $this->get(secPanelHome($panel))->assertSuccessful(); // only 20 idle minutes since the last request

    $this->travel(31)->minutes();
    $this->get(secPanelHome($panel))->assertRedirect(secLoginOf($panel));
    $this->assertGuest($panel === 'lunar' ? 'staff' : 'web');
})->with(['lunar', 'portal']);

it('ends a session 12 hours after sign-in even when it was active a moment ago', function (string $panel) {
    secSignInTo($panel);

    $this->withSession(['session_started_at' => now()->subHours(12)->subMinute()->getTimestamp(), 'session_last_seen_at' => now()->getTimestamp()])
        ->get(secPanelHome($panel))
        ->assertRedirect(secLoginOf($panel));
})->with(['lunar', 'portal']);

it('keeps a session just inside the 12 hour limit', function (string $panel) {
    secSignInTo($panel);

    $this->withSession(['session_started_at' => now()->subHours(11)->subMinutes(59)->getTimestamp(), 'session_last_seen_at' => now()->getTimestamp()])
        ->get(secPanelHome($panel))
        ->assertSuccessful();
})->with(['lunar', 'portal']);

it('ends a Livewire update past the limit with a 403 instead of a redirect', function () {
    config(['session.lifetime' => 30]);
    signedIn(staffMember());
    $this->get('/admin/dashboard')->assertSuccessful();
    $this->travel(31)->minutes();

    $this->withHeader('X-Livewire', '1')->get('/admin/dashboard')->assertForbidden();
});
