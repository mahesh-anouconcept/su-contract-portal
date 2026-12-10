<?php

namespace App\Auth;

use App\Audit\EntryPointUserResolver;
use App\Audit\StaffAudit;
use App\Auth\Notifications\StaffInvited;
use App\Models\Role;
use App\Models\StaffInvitation;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use LogicException;
use Lunar\Admin\Models\Staff;
use SensitiveParameter;

/**
 * The only way staff invitations are issued, resent, accepted or revoked.
 *
 * - A link is a signed URL carrying 40 random bytes; only the sha256 hash is stored. It lasts 72 hours.
 * - Each change locks the invitee's staff row first, inside a transaction, so concurrent requests
 *   for one invitee run one after another. A partial unique index keeps one active invitation each.
 * - Only pending staff (never activated) can be invited or accept. Accepting sets the password and
 *   activates the account; it never signs anyone in.
 */
final class StaffInvitations
{
    public const RESENDS_PER_HOUR = 3;

    /** Staff with the invite permission invite a pending staff member: any earlier link is revoked, the new one is emailed. */
    public function invite(Staff $invitee, Staff $by): void
    {
        // The email is sent inside the transaction: if it fails, the old link is not revoked.
        DB::transaction(function () use ($invitee, $by): void {
            SuperAdminFloor::lock(); // first, like every staff-access change; the actor is checked under it
            $this->authorize($by);
            $invitee->notify(new StaffInvited((string) $this->issue($invitee, $by)));
        });
    }

    /**
     * Creates a pending staff member, gives them the chosen roles (under StaffRoles' grant rules)
     * and emails their invitation. If any part fails, nothing is created and no email is sent.
     *
     * @param  list<int>  $roleIds
     */
    public function inviteNew(string $email, string $firstName, string $lastName, array $roleIds, Staff $by): Staff
    {
        return DB::transaction(function () use ($email, $firstName, $lastName, $roleIds, $by): Staff {
            // The staff-access lock comes first, before the actor is checked and before the first
            // audit row: the order every role change uses.
            SuperAdminFloor::lock();
            $this->authorize($by);
            $staff = app(StaffRoles::class)->createWithRoles(fn (): Staff => $this->createPending($email, $firstName, $lastName, $by), $roleIds, $by);
            $staff->notify(new StaffInvited((string) $this->issue($staff, $by)));

            return $staff;
        });
    }

    /** An admin revokes the invitee's active link. */
    public function revoke(Staff $invitee, Staff $by): void
    {
        DB::transaction(function () use ($invitee, $by): void {
            SuperAdminFloor::lock();
            $this->authorize($by);
            $this->lockInvitee($invitee->getKey());
            $this->revokeActive($invitee->getKey());
        });
    }

    /**
     * The invitation a token belongs to, if it is the invitee's current one (not used or revoked,
     * possibly expired) and the invitee is still pending. Null for every other token.
     */
    public function current(#[SensitiveParameter] string $token): ?StaffInvitation
    {
        $invitation = StaffInvitation::query()->active()->where('token_hash', $this->hash($token))->first();

        if ($invitation === null) {
            return null;
        }

        $invitee = Staff::query()->find($invitation->staff_id);

        return $invitee !== null && $invitee->getAttribute('activated_at') === null ? $invitation : null;
    }

    /** Sets the password and activates the account. False if the link is not current or has expired. */
    public function accept(#[SensitiveParameter] string $token, #[SensitiveParameter] string $password): bool
    {
        $found = $this->current($token);

        if ($found === null || $found->hasExpired()) {
            return false;
        }

        return DB::transaction(function () use ($found, $password): bool {
            // Activating changes who may count as a super admin: the staff-access lock comes before the row lock.
            SuperAdminFloor::lock();
            $invitee = $this->lockInvitee($found->staff_id);
            $invitation = StaffInvitation::query()->whereKey($found->getKey())->lockForUpdate()->first();

            if ($invitation === null || $invitation->used_at !== null || $invitation->revoked_at !== null
                || $invitation->hasExpired() || $invitee->getAttribute('activated_at') !== null) {
                return false;
            }

            $activatedAt = now();
            // No remember token: remember-me is off, so sign-out never has one to rotate unaudited.
            $invitee->forceFill([
                'password' => $password,
                'activated_at' => $activatedAt,
            ])->save();

            $invitation->used_at = $activatedAt;
            $invitation->save();

            // A guest flow: the actor is whoever is signed in on the staff guard, normally nobody.
            StaffAudit::record($invitee, 'staff_activated', EntryPointUserResolver::resolve(), ['activated_at' => null], ['activated_at' => $activatedAt->toIso8601String()]);

            return true;
        });
    }

    /**
     * "Send me a new link" from the invitee's current, expired link. The new link goes only to the
     * email on file, at most 3 times an hour. Returns false if the token may not resend at all
     * (not current, or not yet expired); true otherwise, whether or not the limit allowed a send.
     */
    public function resend(#[SensitiveParameter] string $token): bool
    {
        $found = $this->current($token);

        if ($found === null || ! $found->hasExpired()) {
            return false;
        }

        $key = 'staff-invitation:resend:'.$found->staff_id;

        if (RateLimiter::tooManyAttempts($key, self::RESENDS_PER_HOUR)) {
            return true;
        }

        RateLimiter::hit($key, 3600);

        // The email is sent inside the transaction: if it fails, the current link stays as it was.
        DB::transaction(function () use ($found): void {
            $invitee = Staff::query()->findOrFail($found->staff_id);
            $url = $this->issue($invitee, null, replacing: $found);

            if ($url !== null) {
                $invitee->notify(new StaffInvited($url));
            }
        });

        return true;
    }

    /** Console only: the very first staff admin, when no staff record exists at all. Returns the link. */
    public function createFirstAdmin(string $email, string $firstName, string $lastName): string
    {
        return $this->asFirstAdminCommand(function () use ($email, $firstName, $lastName): string {
            if (Staff::withTrashed()->exists()) {
                throw new FirstAdminRefused('Staff records already exist. Invite new staff from the staff panel.');
            }

            // The super_admin role is given at issue, not acceptance: one audited step, and the
            // pending admin still can't sign in until they accept and set up their app.
            $roles = app(StaffRoles::class);
            $roles->seedRoles();
            $staff = $this->createPending($email, $firstName, $lastName, null);
            $roles->assignFromConsole($staff, [Role::SUPER_ADMIN]);

            return (string) $this->issue($staff, null);
        });
    }

    /** Console only: a new link for the one pending, never-activated first admin. Returns the link. */
    public function reissueFirstAdmin(string $email): string
    {
        return $this->asFirstAdminCommand(function () use ($email): string {
            $everyone = Staff::withTrashed()->lockForUpdate()->get();
            $staff = $everyone->first();

            if ($everyone->count() !== 1 || $staff === null || $staff->trashed() || ! $staff->hasRole(Role::SUPER_ADMIN, StaffRoles::GUARD)
                || $staff->getAttribute('activated_at') !== null || Str::lower($staff->email) !== Str::lower($email)) {
                throw new FirstAdminRefused('Reissue only works while the only staff record is the pending first admin with this email.');
            }

            return (string) $this->issue($staff, null);
        });
    }

    /**
     * Revokes the invitee's active link and creates a new one, under the invitee's row lock.
     * With $replacing, does nothing (returns null) unless that invitation is still the active one.
     */
    private function issue(Staff $invitee, ?Staff $by, ?StaffInvitation $replacing = null): ?string
    {
        return DB::transaction(function () use ($invitee, $by, $replacing): ?string {
            $locked = $this->lockInvitee($invitee->getKey());

            if ($locked->getAttribute('activated_at') !== null) {
                throw new LogicException('Only pending staff can be invited.');
            }

            if ($replacing !== null && StaffInvitation::query()->active()->where('staff_id', $locked->getKey())->value('id') !== $replacing->getKey()) {
                return null;
            }

            $this->revokeActive($locked->getKey());

            $token = bin2hex(random_bytes(40));
            StaffInvitation::query()->create([
                'staff_id' => $locked->getKey(),
                'token_hash' => $this->hash($token),
                'expires_at' => now()->addHours(StaffInvitation::LIFETIME_HOURS),
                'created_by' => $by?->getKey(),
            ]);

            // The link outlives the 72-hour token on purpose: an expired token's page offers a new link.
            return URL::temporarySignedRoute('staff-invitation.show', now()->addDays(30), ['token' => $token]);
        });
    }

    private function createPending(string $email, string $firstName, string $lastName, ?Staff $by): Staff
    {
        $staff = new Staff;
        $staff->forceFill([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'password' => Str::random(64), // unusable until the invitation sets one
            'activated_at' => null,
        ])->save();

        StaffAudit::record($staff, 'created', $by, [], [
            'email' => $email, 'first_name' => $firstName, 'last_name' => $lastName,
        ]);

        return $staff;
    }

    private function revokeActive(int $staffId): void
    {
        foreach (StaffInvitation::query()->active()->where('staff_id', $staffId)->lockForUpdate()->get() as $invitation) {
            $invitation->revoked_at = now();
            $invitation->save();
        }
    }

    private function lockInvitee(int $staffId): Staff
    {
        return Staff::query()->whereKey($staffId)->lockForUpdate()->firstOrFail();
    }

    private function authorize(Staff $by): void
    {
        // The signed-in person, re-read, with the permission read from the database (not the cache).
        $fresh = $by->is(Auth::guard('staff')->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveStaffWithMfa($fresh) || ! app(StaffRoles::class)->permissionsOf($fresh)->contains('Create:Staff')) {
            throw new AuthorizationException('Only active staff with MFA and the "Invite staff" permission may manage staff invitations.');
        }
    }

    /** @param Closure(): string $callback */
    private function asFirstAdminCommand(Closure $callback): string
    {
        if (! app()->runningInConsole()) {
            throw new FirstAdminRefused('The first admin can only be invited from the console.');
        }

        return Cache::lock('staff:first-admin', 30)->block(10, fn (): string => DB::transaction($callback));
    }

    private function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}
