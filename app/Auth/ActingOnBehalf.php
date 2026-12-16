<?php

namespace App\Auth;

use App\Audit\AuditRow;
use App\ContractEngine\ClientIdentity;
use App\Exceptions\ActingRefused;
use App\Filament\Staff\Pages\PersonRecord;
use App\Http\Middleware\ClientPanelAccess;
use App\Models\ActingSession;
use App\Models\Membership;
use App\Models\Scopes\ContractScope;
use App\Models\User;
use App\Security\SecurityAlerts;
use App\Support\ContractContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * Act on behalf (Redesign R7): a staff member signs in to the client portal as one person, in the
 * same browser session, to help them. The staff sign-in is never changed or upgraded: the person's
 * `web` sign-in exists only while an acting session is open.
 *
 * Controls, all enforced here on the server:
 * - the `ActOnBehalf:Membership` permission (super admin by default), active staff with MFA;
 * - the person is in a contract the staff member may see, is active, activated, not a leaver or
 *   recipient, in an open contract, and is not a staff member;
 * - a reason of 10 to 500 characters, and a fresh one-time code consumed once (StepUp);
 * - 30 minutes, no extension; one open session per staff member; no sign-in over an existing
 *   client sign-in in the same browser;
 * - the session ID is regenerated at start and at end; no remember cookie, no sign-in event or
 *   email for the person, and no change to the person's other sessions;
 * - every request checks the session again (current()); losing the permission or the contract, or
 *   signing out of the staff panel, ends it;
 * - super admins are alerted at the start.
 *
 * Audit rows written while acting name the person as actor and carry the staff member's id.
 */
final class ActingOnBehalf
{
    public const PERMISSION = 'ActOnBehalf:Membership';

    public const STEP_UP = 'act_on_behalf';

    public const MINUTES = 30;

    public const WARN_MINUTES = 5;

    private const SESSION_KEY = 'acting_on_behalf_session';

    private const GUARD = 'web';

    /** The session this request found ended, so the middleware can send the staff member back. */
    private ?ActingSession $endedHere = null;

    public function __construct(private readonly StepUp $stepUp, private readonly ContractContext $context) {}

    /** Is a session key held by this browser session? (It may still turn out to be ended: ask current().) */
    public static function inSession(): bool
    {
        return Session::has(self::SESSION_KEY);
    }

    /** The session this request has just ended (expired, lost permission, ...), if any. */
    public function endedHere(): ?ActingSession
    {
        return $this->endedHere;
    }

    /** The step-up target for one person. */
    public static function target(Membership $person): string
    {
        return (string) $person->getKey();
    }

    /** May this staff member act on behalf of people at all? */
    public static function mayAct(mixed $staff): bool
    {
        return $staff instanceof Staff && PanelAccess::isActiveStaffWithMfa($staff) && $staff->can(self::PERMISSION);
    }

    /** May this staff member act for this person? Everything except the code and the reason. */
    public static function refusalFor(mixed $staff, Membership $person): ?string
    {
        if (! self::mayAct($staff)) {
            return 'Your role does not allow you to act on behalf of a person.';
        }

        $user = User::query()->find($person->user_id);

        if (! StaffContracts::allows($staff, (int) $person->contract_id)) {
            return 'You cannot act for people in this contract.';
        }

        if ($user !== null && blank($user->getAppAuthenticationSecret())) {
            return 'This person has not set up their authenticator app yet, so the portal would ask them to do it.';
        }

        if ($user === null || $person->is_recipient || ! $person->isActive() || $person->left_on !== null
            || ClientMembership::openContractOf($user)?->getKey() !== $person->contract_id) {
            return 'This person cannot be acted for: they are a leaver, deactivated, do not sign in, or their contract has ended.';
        }

        if (Staff::query()->where('email', 'ilike', addcslashes((string) $user->getAttribute('email'), '\\%_'))->exists()) {
            return 'Staff members cannot be acted for.';
        }

        return null;
    }

    /**
     * Starts the session. The caller has already confirmed the one-time code (StepUp::confirm) for
     * STEP_UP and target(); it is consumed here, once.
     *
     * @throws ActingRefused|ValidationException
     */
    public function start(Staff $staff, Membership $person, string $reason): ActingSession
    {
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:10', 'max:500']], ['reason.min' => 'Give a reason of at least 10 characters.', 'reason.max' => 'Keep the reason to 500 characters.'])->validate();

        if (Auth::guard(StaffRoles::GUARD)->id() !== $staff->getKey()) {
            throw new ActingRefused('Acting for someone else’s sign-in');
        }

        $refusal = self::refusalFor($staff, $person);
        if ($refusal !== null) {
            throw new ActingRefused($refusal);
        }

        if (Auth::guard(self::GUARD)->check() || Session::has(self::SESSION_KEY)) {
            throw new ActingRefused('Starting a session while this browser is signed in to a client portal');
        }

        $session = DB::transaction(function () use ($staff, $person, $reason): ActingSession {
            // Locked first: one start at a time per staff member, and abandoned sessions are closed.
            Staff::query()->whereKey($staff->getKey())->lockForWrite()->firstOrFail();
            $this->closeAbandoned($staff);

            if (ActingSession::withoutGlobalScope(ContractScope::class)->where('staff_id', $staff->getKey())->whereNull('ended_at')->exists()) {
                throw new ActingRefused('A second session');
            }

            if (! $this->stepUp->consume(StaffRoles::GUARD, self::STEP_UP, self::target($person))) {
                throw new ActingRefused('Starting without a fresh code from your authenticator app');
            }

            $session = new ActingSession;
            $session->forceFill([
                'contract_id' => $person->contract_id, 'staff_id' => $staff->getKey(), 'user_id' => $person->user_id,
                'membership_id' => $person->getKey(), 'reason' => $reason,
                'started_at' => now(), 'expires_at' => now()->addMinutes(self::MINUTES),
                'ip_address' => Request::ip(), 'user_agent' => mb_substr((string) Request::userAgent(), 0, 500),
            ]);

            // The new row joins the person's contract, then the context goes back as it was.
            $this->context->run($person->contract, fn () => $session->save());

            return $session;
        });

        $this->signInPerson($session);

        DB::transaction(fn () => AuditRow::write(User::query()->findOrFail($session->user_id), 'acting_started', Auth::guard(self::GUARD)->user(),
            [], ['acting_session' => $session->getKey(), 'reason' => $session->reason, 'ends_at' => $session->expires_at->toIso8601String()], $session->contract_id, $session->staff_id));

        SecurityAlerts::raise("act-on-behalf:{$session->getKey()}", 'A staff member started acting on behalf of a client person', [
            "Staff member id: {$staff->getKey()}.",
            "Person (membership) id: {$person->getKey()}, contract id: {$person->contract_id}.",
            "Session id: {$session->getKey()}. It ends by itself after ".self::MINUTES.' minutes.',
        ]);

        return $session;
    }

    /**
     * The open session of this browser session, or null. Every check is made again on each call, so
     * a lost permission or contract, an elapsed limit or a staff sign-out ends the session here.
     * Callers on a client request: the panel middleware, which also redirects when this returns null
     * but a session key is still present (see endedBy()).
     */
    public function current(): ?ActingSession
    {
        $id = Session::get(self::SESSION_KEY);

        if (! is_int($id)) {
            return null;
        }

        $session = ActingSession::withoutGlobalScope(ContractScope::class)->find($id);

        if ($session === null || $session->ended_at !== null) {
            $this->endedHere = $session;
            $this->forgetPerson();

            return null;
        }

        $reason = $this->endReasonFor($session);

        if ($reason !== null) {
            $this->end($session, $reason);

            return null;
        }

        return $session;
    }

    /** Is the current request acting? (No end checks: use current() on entry to a request.) */
    public static function active(): bool
    {
        return app(self::class)->openSessionOfRequest() !== null;
    }

    /** The staff id to record on audit rows written for $actor in this request, or null. */
    public static function staffIdFor(mixed $actorType, mixed $actorId): ?int
    {
        $held = Session::get(self::SESSION_KEY.'_actor');

        return is_array($held) && $actorType === (new User)->getMorphClass() && (int) $actorId === $held['user'] ? $held['staff'] : null;
    }

    /** Refuses with the plain-language reason when a session is open in this request. */
    public static function refuseWhileActing(string $what): void
    {
        if (self::active()) {
            self::recordBlocked($what);

            throw new ActingRefused($what);
        }
    }

    /** Writes a "blocked" row for an attempt that was refused. A failure to write never changes the refusal. */
    public static function recordBlocked(string $what): void
    {
        try {
            $session = app(self::class)->openSessionOfRequest();

            if ($session !== null) {
                DB::transaction(fn () => AuditRow::write(User::query()->findOrFail($session->user_id), 'acting_blocked', User::query()->find($session->user_id),
                    [], ['acting_session' => $session->getKey(), 'what' => mb_substr($what, 0, 200)], $session->contract_id, $session->staff_id));
            }
        } catch (\Throwable $failed) {
            report($failed);
        }
    }

    /** Ends the session now (the End button, or the staff panel signing out). */
    public function end(ActingSession $session, string $reason): void
    {
        $this->endedHere = $session;

        if ($session->ended_at === null) {
            $this->context->run($session->contract()->firstOrFail(), fn () => DB::transaction(function () use ($session, $reason): void {
                $locked = ActingSession::query()->whereKey($session->getKey())->lockForWrite()->firstOrFail();

                if ($locked->ended_at === null) {
                    $locked->forceFill(['ended_at' => now(), 'end_reason' => $reason])->save();
                    AuditRow::write(User::query()->findOrFail($locked->user_id), 'acting_ended', User::query()->find($locked->user_id),
                        [], ['acting_session' => $locked->getKey(), 'end_reason' => $reason], $locked->contract_id, $locked->staff_id);
                }
            }));
        }

        $this->forgetPerson();
    }

    /**
     * What the banner shows, or null when this request is not acting.
     *
     * @return array{person: string, contract: string, staff: string, started: string, ends: string, expiresAt: Carbon}|null
     */
    public function banner(): ?array
    {
        if (! self::inSession() || ! self::active()) {
            return null;
        }

        $session = ActingSession::withoutGlobalScope(ContractScope::class)->with(['staff', 'contract', 'membership' => fn ($relation) => $relation->withoutGlobalScope(ContractScope::class), 'membership.user'])->find(Session::get(self::SESSION_KEY));

        if ($session === null || $session->ended_at !== null) {
            return null;
        }

        $time = fn (Carbon $at): string => $at->copy()->timezone('Australia/Sydney')->format('g:i a');

        return [
            'person' => (string) $session->membership->user->name,
            'contract' => app(ClientIdentity::class)->legalName($session->contract),
            'staff' => trim($session->staff->first_name.' '.$session->staff->last_name),
            'started' => $time($session->started_at),
            'ends' => $time($session->expires_at),
            'expiresAt' => $session->expires_at,
        ];
    }

    /** The staff panel signed out: end this browser session's acting session (if any) and drop the person's sign-in. */
    public function endForStaffSignOut(): void
    {
        $id = Session::get(self::SESSION_KEY);
        $session = is_int($id) ? ActingSession::withoutGlobalScope(ContractScope::class)->find($id) : null;

        $session === null ? $this->forgetPerson() : $this->end($session, 'staff_signed_out');
    }

    /** The staff member's own return address after the session ends: the person's record. */
    public static function returnUrl(ActingSession $session): string
    {
        return PersonRecord::getUrl(['contract' => $session->contract->slug, 'personId' => $session->membership_id], panel: PanelAccess::STAFF_PANEL);
    }

    /** @return ActingSession|null the open session, without end checks */
    private function openSessionOfRequest(): ?ActingSession
    {
        $held = Session::get(self::SESSION_KEY.'_actor');

        return is_array($held) && Auth::guard(self::GUARD)->id() === $held['user']
            ? ActingSession::withoutGlobalScope(ContractScope::class)->whereNull('ended_at')->find(Session::get(self::SESSION_KEY))
            : null;
    }

    private function endReasonFor(ActingSession $session): ?string
    {
        $staff = Auth::guard(StaffRoles::GUARD)->user();

        return match (true) {
            now()->greaterThanOrEqualTo($session->expires_at) => 'expired',
            ! $staff instanceof Staff || $staff->getKey() !== $session->staff_id => 'staff_signed_out',
            ! self::mayAct($staff) => 'permission_lost',
            ! StaffContracts::allows($staff, $session->contract_id) => 'access_lost',
            Auth::guard(self::GUARD)->id() !== $session->user_id
                || (int) Session::get(ClientPanelAccess::SESSION_VERSION, 0) !== (int) User::query()->whereKey($session->user_id)->value('session_version') => 'person_changed',
            ! $this->personStillOpen($session) => 'person_unavailable',
            default => null,
        };
    }

    private function personStillOpen(ActingSession $session): bool
    {
        $user = User::query()->find($session->user_id);

        return $user !== null && ClientMembership::openContractOf($user)?->getKey() === $session->contract_id;
    }

    /** Closes this staff member's open sessions that are past their limit (a browser closed without ending). */
    private function closeAbandoned(Staff $staff): void
    {
        $stale = ActingSession::withoutGlobalScope(ContractScope::class)->where('staff_id', $staff->getKey())->whereNull('ended_at')->where('expires_at', '<=', now())->get();

        foreach ($stale as $session) {
            $this->end($session, 'expired');
        }
    }

    /**
     * Signs the person in on the client guard without a Login event (no sign-in email or security
     * event for the person) and without a remember cookie, then regenerates the session ID.
     */
    private function signInPerson(ActingSession $session): void
    {
        $user = User::query()->findOrFail($session->user_id);
        $guard = Auth::guard(self::GUARD);

        $guard->setUser($user);
        Session::put($guard->getName(), $user->getAuthIdentifier());
        Session::put(ClientPanelAccess::SESSION_VERSION, (int) $user->getAttribute('session_version'));
        Session::put(self::SESSION_KEY, $session->getKey());
        Session::put(self::SESSION_KEY.'_actor', ['user' => $user->getKey(), 'staff' => $session->staff_id]);
        Session::regenerate();
    }

    /** Signs the person out of this browser session only, and regenerates the session ID. The staff sign-in stays. */
    private function forgetPerson(): void
    {
        $guard = Auth::guard(self::GUARD);

        if (Session::has(self::SESSION_KEY) || Session::has(self::SESSION_KEY.'_actor')) {
            $guard->forgetUser();
            Session::forget([$guard->getName(), 'password_hash_'.self::GUARD, self::SESSION_KEY, self::SESSION_KEY.'_actor', ClientPanelAccess::SESSION_VERSION]);
            Session::regenerate();
        }
    }
}
