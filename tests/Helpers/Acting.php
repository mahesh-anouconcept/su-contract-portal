<?php

use App\Auth\ActingOnBehalf;
use App\Models\ActingSession;
use App\Models\Membership;
use App\Models\Scopes\ContractScope;
use App\Support\ContractContext;
use Lunar\Admin\Models\Staff;

/**
 * A client world and the people to act for. The staff member is a super admin by default and is
 * signed in on the staff guard; the browser session is started so the acting session can live in it.
 *
 * @return array<string, mixed>
 */
function actingWorld(): array
{
    $w = clientWorld();
    $staff = superAdmin(['first_name' => 'Priya', 'last_name' => 'Nair']);
    test()->withSession([]);
    signedIn($staff);

    return $w + ['staff' => $staff];
}

/** Starts a session the way the person page does: a fresh code confirmed, then start(). */
function startActing(Staff $staff, Membership $person, string $reason = 'Helping by phone: cannot sign in', int $steps = 0): ActingSession
{
    signedIn($staff);
    stepUp($staff, ActingOnBehalf::STEP_UP, $person->id, $steps);

    return app(ActingOnBehalf::class)->start($staff, $person, $reason);
}

/** The staff person page, rendered through the real stack (a GET), with the staff member signed in. */
function staffPersonPageHtml(Staff $staff, Membership $person): string
{
    signedIn($staff);
    app(ContractContext::class)->clear(); // as on a staff request

    return test()->get('/admin/contracts/'.$person->contract->slug.'/people/'.$person->id)->assertOk()->getContent();
}

/** The session row as stored, read the way staff screens do (no contract context on a staff request). */
function storedSession(ActingSession $session): ActingSession
{
    return ActingSession::withoutGlobalScope(ContractScope::class)->findOrFail($session->id);
}
