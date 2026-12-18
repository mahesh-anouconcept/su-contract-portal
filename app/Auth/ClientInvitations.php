<?php

namespace App\Auth;

use App\Allowances\Allowances;
use App\Auth\Notifications\ClientInvited;
use App\ContractEngine\AccountLock;
use App\ContractEngine\AccountTree;
use App\ContractEngine\StructureLimits;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\User;
use App\Models\UserInvitation;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Lunar\Admin\Models\Staff;
use SensitiveParameter;
use Throwable;

/**
 * Client invitations: the link a new client person uses to set their password. Issued only for an
 * existing, pending membership, by a client admin who may see that person, or by Southern
 * Uniforms staff for a contract's main admin. The signed link carries the contract, so a guest's
 * request runs inside that contract and never reads another contract's invitations.
 */
final class ClientInvitations
{
    public const RESENDS_PER_HOUR = 3;

    public const STAFF_PERMISSION = 'Create:Membership';

    public function __construct(
        private readonly ClientAccess $access,
        private readonly ContractContext $context,
    ) {}

    /** A client admin adds a person and sends their invitation. */
    public function inviteNew(string $name, string $email, int $accountId, int $roleId, Membership $by): Membership
    {
        return DB::transaction(function () use ($name, $email, $accountId, $roleId, $by): Membership {
            $this->lockContract();
            $membership = $this->access->addPerson($name, $email, $accountId, $roleId, $by);
            $this->send($membership, createdBy: $by);

            return $membership;
        });
    }

    /** A client admin sends a pending person a new link (the old one stops working). */
    public function resend(Membership $target, Membership $by): void
    {
        DB::transaction(function () use ($target, $by): void {
            $this->lockContract();
            [$actor, $locked] = $this->access->lockActorAndTarget($by, $target, ClientPermissions::INVITE_PEOPLE);
            $this->send($locked, createdBy: $actor);
        });
    }

    /**
     * Southern Uniforms staff add a contract's main client admin and send their invitation. Refused
     * while the contract already has an active main admin.
     */
    public function inviteMainAdmin(Contract $contract, string $name, string $email, int $accountId, Staff $by): Membership
    {
        return $this->context->run($contract, fn (): Membership => DB::transaction(function () use ($contract, $name, $email, $accountId, $by): Membership {
            $staff = $this->staffWhoMayInvite($by, $contract);

            // Lock order: contract row, then account row, as AccountTree does.
            if (! AccountLock::exists($accountId)) {
                throw new ClientAccessRefused('Choose one of this contract’s accounts.');
            }

            // Checked under the contract lock, which serialises invitations: two at once give this refusal, never a unique-index error. No row lock: ClientAccess locks membership before contract, so locking it here would invert the order.
            if (Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists()) {
                throw new ClientAccessRefused('This contract already has a main admin.');
            }

            app(StructureLimits::class)->assertCanAddUser($accountId);

            if (User::query()->where('email', $email)->exists()) {
                throw new ClientAccessRefused('We can’t invite this email. Contact Southern Uniforms if you need help.');
            }

            $user = new User;
            $user->forceFill(['name' => $name, 'email' => $email, 'password' => bin2hex(random_bytes(32))])->save();

            $membership = new Membership;
            $membership->forceFill(['user_id' => $user->getKey(), 'account_id' => $accountId, 'is_main_admin' => true])->save();
            $this->send($membership, createdBy: null, staff: $staff);

            return $membership;
        }));
    }

    /**
     * Southern Uniforms staff make a person already in the contract its main admin, and place them in the chosen account (the head office
     * by default on the screen). The same permission, contract lock order and one-main-admin rule as inviteMainAdmin(); nothing is emailed,
     * because the person already has their invitation or sign-in. Only an active person who signs in qualifies, never a recipient who has
     * no sign-in, someone who has left or someone who is deactivated.
     */
    public function chooseMainAdmin(Contract $contract, int $membershipId, int $accountId, Staff $by): Membership
    {
        return $this->context->run($contract, fn (): Membership => DB::transaction(function () use ($membershipId, $accountId, $by, $contract): Membership {
            $this->staffWhoMayInvite($by, $contract);

            // Lock order: contract row, then account row (as AccountTree), then the person.
            if (! AccountLock::exists($accountId)) {
                throw new ClientAccessRefused('Choose one of this contract’s accounts.');
            }

            if (! app(AccountTree::class)->allowsSignIn($accountId)) {
                throw new ClientAccessRefused('People can’t sign in under a sub-agent account. Choose another account.');
            }

            if (Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists()) {
                throw new ClientAccessRefused('This contract already has a main admin.');
            }

            $person = Membership::query()->whereKey($membershipId)->lockForWrite()->first() ?? throw new ClientAccessRefused('That person isn’t in this contract.');

            if ($person->is_recipient || $person->left_on !== null || ! $person->isActive()) {
                throw new ClientAccessRefused('Choose a person who can sign in: not someone who has left, been deactivated or has no sign-in.');
            }

            if ((int) $person->account_id !== $accountId) {
                app(StructureLimits::class)->assertCanAddUser($accountId, (int) $person->getKey());
            }

            $person->forceFill(['is_main_admin' => true, 'account_id' => $accountId])->save();

            return $person;
        }));
    }

    /**
     * Southern Uniforms staff add a person to a contract (never the main admin) and, when asked,
     * send their invitation. The account must be one of the contract's and must allow people to
     * sign in (a sub-agent's customers are recipients, not logins). The role is one of the
     * contract's own roles, below the main admin. Without $send the person waits, with no email,
     * until sendByStaff() is called.
     */
    public function inviteNewByStaff(Contract $contract, string $name, string $email, int $accountId, int $roleId, Staff $by, bool $send): Membership
    {
        return $this->context->run($contract, fn (): Membership => DB::transaction(function () use ($contract, $name, $email, $accountId, $roleId, $by, $send): Membership {
            $staff = $this->staffWhoMayInvite($by, $contract);

            if (! AccountLock::exists($accountId)) {
                throw new ClientAccessRefused('Choose one of this contract’s accounts.');
            }

            if (! app(AccountTree::class)->allowsSignIn($accountId)) {
                throw new ClientAccessRefused('People can’t sign in under a sub-agent account. Choose another account.');
            }

            $role = ClientRole::query()->whereKey($roleId)->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->first();

            if ($role === null) {
                throw new ClientAccessRefused('Choose one of this contract’s roles.');
            }

            app(StructureLimits::class)->assertCanAddUser($accountId);

            if (User::query()->where('email', $email)->exists()) {
                throw new ClientAccessRefused('We can’t invite this email. Contact Southern Uniforms if you need help.');
            }

            $user = new User;
            $user->forceFill(['name' => $name, 'email' => $email, 'password' => bin2hex(random_bytes(32))])->save();

            $membership = new Membership;
            $membership->forceFill(['user_id' => $user->getKey(), 'account_id' => $accountId, 'client_role_id' => $role->getKey()])->save();

            if ($send) {
                $this->send($membership, createdBy: null, staff: $staff);
            }

            return $membership;
        }));
    }

    /** Staff send (or resend) a waiting person's invitation. The person must belong to a contract the staff member may see. */
    public function sendByStaff(Contract $contract, int $membershipId, Staff $by): void
    {
        $this->context->run($contract, fn () => DB::transaction(function () use ($contract, $membershipId, $by): void {
            $staff = $this->staffWhoMayInvite($by, $contract);
            $membership = Membership::query()->whereKey($membershipId)->first() ?? throw new ClientAccessRefused('That person isn’t in this contract.');
            $this->send($membership, createdBy: null, staff: $staff);
        }));
    }

    public function staffWhoMayInvite(Staff $by, Contract $contract): Staff
    {
        SuperAdminFloor::lock(); // the actor's roles are re-read after any role change in flight commits
        $staff = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($staff === null || ! PanelAccess::isActiveStaffWithMfa($staff) || ! app(StaffRoles::class)->permissionsOf($staff)->contains(self::STAFF_PERMISSION)
            || ! StaffContracts::allows($staff, $contract->getKey())) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $staff;
    }

    /**
     * The invitation a token belongs to in the current contract, if it is current (not used or
     * revoked, possibly expired) and its person is still pending. Null for every other token.
     */
    public function current(#[SensitiveParameter] string $token): ?UserInvitation
    {
        $invitation = UserInvitation::query()->usable()->where('token_hash', $this->hash($token))->first();
        $user = $invitation === null ? null : User::query()->find($invitation->membership?->user_id);

        return $user !== null && $user->getAttribute('activated_at') === null ? $invitation : null;
    }

    /** Sets the password and activates the person. False if the link is not current or has expired. */
    public function accept(#[SensitiveParameter] string $token, #[SensitiveParameter] string $password): bool
    {
        $found = $this->current($token);

        if ($found === null || $found->hasExpired()) {
            return false;
        }

        return DB::transaction(function () use ($found, $password): bool {
            $membership = Membership::query()->whereKey($found->membership_id)->lockForWrite()->firstOrFail();
            $user = User::query()->whereKey($membership->user_id)->lockForWrite()->firstOrFail();
            $invitation = UserInvitation::query()->whereKey($found->getKey())->lockForWrite()->first();

            if ($invitation === null || $invitation->used_at !== null || $invitation->revoked_at !== null || $invitation->held_until_publish
                || $invitation->hasExpired() || $user->getAttribute('activated_at') !== null || ! $membership->isActive()) {
                return false;
            }

            $user->forceFill(['password' => $password, 'activated_at' => now()])->save();
            app(TermsAcceptance::class)->accept($user); // the tick on the set-up page, checked by the form request; audited like any acceptance
            $invitation->forceFill(['used_at' => now()])->save();
            app(Allowances::class)->start($membership); // Task 12A: their allowance starts now

            return true;
        });
    }

    /**
     * "Send me a new link" from a current, expired link: to the email on file only, at most 3 times
     * an hour. False if the token may not resend at all.
     */
    public function resendExpired(#[SensitiveParameter] string $token): bool
    {
        $found = $this->current($token);

        if ($found === null || ! $found->hasExpired()) {
            return false;
        }

        $key = 'client-invitation:resend:'.$found->membership_id;

        if (! RateLimiter::tooManyAttempts($key, self::RESENDS_PER_HOUR)) {
            RateLimiter::hit($key, 3600);
            DB::transaction(fn () => $this->send(Membership::query()->findOrFail($found->membership_id), createdBy: null, replacing: $found));
        }

        return true;
    }

    /**
     * Revokes the person's active link and sends a new one, under the membership's row lock. With
     * $replacing, does nothing unless that invitation is still the active one.
     */
    private function send(Membership $membership, ?Membership $createdBy, ?Staff $staff = null, ?UserInvitation $replacing = null): void
    {
        // Lock order everywhere: contract, then membership, then invitation (the same as a publish releasing held invitations).
        // The contract lock also makes "is this contract still unpublished?" below safe against a publish running now.
        $this->lockContract();
        $locked = Membership::query()->whereKey($membership->getKey())->lockForWrite()->firstOrFail();
        $user = User::query()->findOrFail($locked->user_id);

        if ($locked->is_recipient) {
            throw new ClientAccessRefused('This person is a recipient. They don’t sign in, so there is nobody to invite.');
        }

        if ($locked->left_on !== null) {
            throw new ClientAccessRefused('This person has left, so they can’t be sent an invitation.');
        }

        if ($user->getAttribute('activated_at') !== null || ! $locked->isActive()) {
            throw new ClientAccessRefused('Only people who haven’t set their password yet can be sent an invitation.');
        }

        $active = UserInvitation::query()->active()->where('membership_id', $locked->getKey())->lockForWrite()->get();

        if ($replacing !== null && $active->first()?->getKey() !== $replacing->getKey()) {
            return;
        }

        foreach ($active as $old) {
            $old->forceFill(['revoked_at' => now()])->save();
        }

        $token = bin2hex(random_bytes(40));
        $held = $this->holdsInvitations();
        $invitation = new UserInvitation;
        $invitation->forceFill([
            'membership_id' => $locked->getKey(),
            // A held invitation's token is never shown to anyone: its row has a hash nobody holds, and release replaces it.
            'token_hash' => $this->hash($token),
            'expires_at' => now()->addHours(UserInvitation::LIFETIME_HOURS),
            'held_until_publish' => $held,
            'created_by_membership_id' => $createdBy?->getKey(),
            'created_by_staff_id' => $staff?->getKey(),
        ])->save();

        if ($held) {
            return; // saved, audited, and waiting: no email until the contract's first publish
        }

        // The link outlives the 72-hour token on purpose: an expired token's page offers a new link.
        $url = URL::temporarySignedRoute('client-invitation.show', now()->addDays(30), ['contract' => $this->context->id(), 'token' => $token]);
        $user->notify(new ClientInvited($this->context->id(), $url, $this->context->contract()->name));
    }

    /** Takes the contract row lock, the same one ContractPublisher takes. Safe to call again in one transaction. */
    private function lockContract(): void
    {
        Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();
    }

    /**
     * True while the contract in context has no published version. Every invitation made now is
     * saved as held, with no email, and ContractPublisher releases it with the first publish.
     * An invitation to an already published contract is sent straight away.
     */
    public function holdsInvitations(): bool
    {
        return ! ContractVersion::query()->exists();
    }

    /**
     * Releases every held invitation of the contract in context: each gets a new link and one
     * email, sent after the surrounding transaction commits (so a publish that fails sends none).
     * A person who has left, been deactivated or already activated has their held invitation
     * revoked instead. Called only by ContractPublisher, inside the publish transaction.
     *
     * @return int how many emails will be sent
     */
    public function releaseHeld(): int
    {
        $contractId = $this->context->id();
        $contractName = $this->context->contract()->name;
        $sends = [];

        // Contract lock is held by the caller. Then membership, then invitation, as send() does.
        foreach (UserInvitation::query()->held()->pluck('id') as $invitationId) {
            $held = UserInvitation::query()->whereKey($invitationId)->first();
            $membership = $held === null ? null : Membership::query()->whereKey($held->membership_id)->lockForWrite()->first();
            $invitation = $held === null ? null : UserInvitation::query()->held()->whereKey($invitationId)->lockForWrite()->first();

            if ($invitation === null) {
                continue; // released or revoked since we looked
            }

            $user = $membership === null ? null : User::query()->find($membership->user_id);

            if ($membership === null || $user === null || $membership->is_recipient || $membership->left_on !== null
                || ! $membership->isActive() || $user->getAttribute('activated_at') !== null) {
                $invitation->forceFill(['revoked_at' => now()])->save();

                continue;
            }

            $token = bin2hex(random_bytes(40));
            $invitation->forceFill([
                'held_until_publish' => false,
                'token_hash' => $this->hash($token),
                'expires_at' => now()->addHours(UserInvitation::LIFETIME_HOURS),
            ])->save();

            $sends[] = [$user, URL::temporarySignedRoute('client-invitation.show', now()->addDays(30), ['contract' => $contractId, 'token' => $token])];
        }

        DB::afterCommit(function () use ($sends, $contractId, $contractName): void {
            foreach ($sends as [$user, $url]) {
                try {
                    $user->notify(new ClientInvited($contractId, $url, $contractName));
                } catch (Throwable $failed) {
                    report($failed); // the invitation is released; staff can send it again from the People list
                }
            }
        });

        return count($sends);
    }

    /** Staff cancel a person's held invitation: it is revoked and never sent. The person stays in the contract. */
    public function cancelHeld(Contract $contract, int $membershipId, Staff $by): void
    {
        $this->context->run($contract, fn () => DB::transaction(function () use ($contract, $membershipId, $by): void {
            $this->staffWhoMayInvite($by, $contract);
            $held = UserInvitation::query()->held()->where('membership_id', $membershipId)->lockForWrite()->first()
                ?? throw new ClientAccessRefused('That person has no held invitation.');
            $held->forceFill(['revoked_at' => now()])->save();
        }));
    }

    private function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}
