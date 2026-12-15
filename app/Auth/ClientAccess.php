<?php

namespace App\Auth;

use App\ContractEngine\AccountLock;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\StructureLimits;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\Orders\OrderApprovals;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Who a client person is in their contract, what they may do, and every change to client
 * memberships and roles. All reads run inside the current contract (ContractContext).
 *
 * The rules (task 4 plan, 4B and revisions 1-2):
 * - Effective permissions are the role's permissions within the contract's ceiling, checked each
 *   time. The ceiling comes from the contract version in force (ContractVersions::live), so a
 *   new ceiling applies when its version starts, not when it is published. With no version in
 *   force the ceiling is empty: deny by default. The main admin holds the whole ceiling.
 * - You see and manage only people in your own account subtree whose level is strictly below
 *   yours (see down, never sideways). The main admin's subtree is the whole contract.
 * - Only the main admin builds roles. You assign only roles strictly below your level whose
 *   permissions you hold yourself. Nobody changes their own membership.
 * - The actor is always the signed-in client person, re-read under a row lock. Locks are taken in
 *   ascending membership id, so two admins acting on each other can't deadlock.
 * - Lock order is the contract row first, then memberships (ClientInvitations, setActive and moveAccount follow it).
 */
final class ClientAccess
{
    public const GUARD = 'web';

    /** @var array<int, list<string>> the ceiling in force, per contract, for this request */
    private array $ceilings = [];

    public function __construct(private readonly ContractContext $context) {}

    /** The signed-in person's membership in the current contract, or null. */
    public function current(): ?Membership
    {
        $user = Auth::guard(self::GUARD)->user();

        return $user instanceof User
            ? Membership::query()->where('user_id', $user->getKey())->first()
            : null;
    }

    /** @return list<string> */
    public function ceiling(): array
    {
        $id = $this->context->id();

        return $this->ceilings[$id] ??= ClientPermissions::only(
            ContractSnapshot::ceiling((array) app(ContractVersions::class)->live()?->snapshot),
        );
    }

    /** Drops the remembered ceilings. ContractVersions calls this after it publishes. */
    public function forgetCeilings(): void
    {
        $this->ceilings = [];
    }

    /** @return list<string> */
    public function permissionsOf(Membership $membership): array
    {
        if (! $membership->isActive()) {
            return [];
        }

        $ceiling = $this->ceiling();

        if ($membership->is_main_admin) {
            return $ceiling;
        }

        return array_values(array_intersect($ceiling, ClientPermissions::only($membership->role->permissions ?? [])));
    }

    public function can(Membership $membership, string $permission): bool
    {
        return in_array($permission, $this->permissionsOf($membership), true);
    }

    /**
     * The account ids this person may see into: their own account and everything under it.
     *
     * @return list<int>
     */
    public function subtreeOf(Membership $membership): array
    {
        $parents = Account::query()->pluck('parent_id', 'id');
        $ids = [$membership->account_id];

        for ($i = 0; $i < count($ids); $i++) {
            foreach ($parents as $id => $parent) {
                if ($parent === $ids[$i] && ! in_array($id, $ids, true)) {
                    $ids[] = (int) $id;
                }
            }
        }

        return $membership->is_main_admin ? $parents->keys()->map(fn (mixed $id): int => (int) $id)->all() : $ids;
    }

    /**
     * Everyone this person may see and manage: below their level, inside their subtree.
     *
     * @return Collection<int, Membership>
     */
    public function visibleTo(Membership $viewer): Collection
    {
        if (! $viewer->isActive()) {
            return new Collection;
        }

        return Membership::query()
            ->with(['user', 'role', 'account'])
            ->whereIn('account_id', $this->subtreeOf($viewer))
            ->where('is_main_admin', false)
            ->whereHas('role', fn ($role) => $role->where('level', '<', $viewer->level()))
            ->orderBy('id')
            ->get();
    }

    public function canSee(Membership $viewer, Membership $target): bool
    {
        return $this->visibleTo($viewer)->contains(fn (Membership $seen): bool => $seen->is($target));
    }

    /**
     * Roles this person may give: strictly below their level, holding only permissions they hold.
     *
     * @return Collection<int, ClientRole>
     */
    public function assignableRoles(Membership $by): Collection
    {
        $held = $this->permissionsOf($by);

        return ClientRole::query()->where('level', '<', $by->level())->orderByDesc('level')->get()
            ->filter(fn (ClientRole $role): bool => array_diff($this->effectiveRolePermissions($role), $held) === [])
            ->values();
    }

    /**
     * Creates or edits a role. Main admin only; the role's permissions must be within the main
     * admin's own (the contract's ceiling).
     *
     * @param  list<string>  $permissions
     */
    public function saveRole(?ClientRole $role, string $name, int $level, array $permissions, Membership $by): ClientRole
    {
        return DB::transaction(function () use ($role, $name, $level, $permissions, $by): ClientRole {
            $actor = $this->actor($by, mainAdminOnly: true);
            $name = trim($name);

            if ($name === '' || mb_strlen($name) > 60) {
                throw new ClientAccessRefused('Give the role a name of up to 60 characters.');
            }

            if ($level < 1 || $level >= ClientRole::MAIN_ADMIN_LEVEL) {
                throw new ClientAccessRefused('A role’s level must be between 1 and 99.');
            }

            $chosen = ClientPermissions::only($permissions);

            if (count($chosen) !== count(array_unique($permissions)) || array_diff($chosen, $this->permissionsOf($actor)) !== []) {
                throw new ClientAccessRefused('A role can only hold permissions this contract allows.');
            }

            $role = $role === null ? new ClientRole : ClientRole::query()->whereKey($role->getKey())->lockForWrite()->firstOrFail();
            $role->fill(['name' => $name, 'level' => $level, 'permissions' => $chosen])->save();

            return $role;
        });
    }

    /** Deletes a role nobody holds. Main admin only. */
    public function deleteRole(ClientRole $role, Membership $by): void
    {
        DB::transaction(function () use ($role, $by): void {
            $this->actor($by, mainAdminOnly: true);
            $locked = ClientRole::query()->whereKey($role->getKey())->lockForDelete()->firstOrFail();

            if (Membership::query()->where('client_role_id', $locked->getKey())->exists()) {
                throw new ClientAccessRefused('People still hold this role. Give them another role first.');
            }

            $locked->delete();
        });
    }

    /**
     * Adds a pending person to an account with a role, and returns their membership. The caller
     * then sends the invitation (ClientInvitations).
     */
    public function addPerson(string $name, string $email, int $accountId, int $roleId, Membership $by): Membership
    {
        return DB::transaction(function () use ($name, $email, $accountId, $roleId, $by): Membership {
            $actor = $this->actor($by, permission: ClientPermissions::INVITE_PEOPLE);
            $this->assertAccountInSubtree($actor, $accountId);
            $this->lockAccount($accountId);
            $role = $this->assertAssignable($actor, $roleId);
            app(StructureLimits::class)->assertCanAddUser($accountId);

            if (User::query()->where('email', $email)->exists()) {
                throw new ClientAccessRefused('We can’t invite this email. Contact Southern Uniforms if you need help.');
            }

            $user = new User;
            $user->forceFill(['name' => $name, 'email' => $email, 'password' => bin2hex(random_bytes(32))])->save();

            $membership = new Membership;
            $membership->forceFill(['user_id' => $user->getKey(), 'account_id' => $accountId, 'client_role_id' => $role->getKey()])->save();

            return $membership;
        });
    }

    /** Gives a person another role. */
    public function assignRole(Membership $target, int $roleId, Membership $by): void
    {
        DB::transaction(function () use ($target, $roleId, $by): void {
            [$actor, $locked] = $this->lockActorAndTarget($by, $target, ClientPermissions::ASSIGN_ROLES);
            if ($locked->is_recipient) {
                throw new ClientAccessRefused('A recipient has no login, so their role can’t be changed.');
            }

            $role = $this->assertAssignable($actor, $roleId);
            $locked->forceFill(['client_role_id' => $role->getKey()])->save();
        });
    }

    /** Moves a person to another account. Main admin only. */
    public function moveAccount(Membership $target, int $accountId, Membership $by): void
    {
        DB::transaction(function () use ($target, $accountId, $by): void {
            // Lock order: the contract first, then memberships, as setActive and ClientInvitations do.
            Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();
            [$actor, $locked] = $this->lockActorAndTarget($by, $target, mainAdminOnly: true);
            $this->assertAccountInSubtree($actor, $accountId);
            $this->lockAccount($accountId);

            if ($locked->account_id !== $accountId && ! $locked->is_recipient && $locked->isActive() && $locked->left_on === null) {
                app(StructureLimits::class)->assertCanAddUser($accountId, (int) $locked->getKey());
            }

            $locked->forceFill(['account_id' => $accountId])->save();
        });
    }

    /** Deactivates or reactivates a person; deactivating ends their sessions. */
    public function setActive(Membership $target, bool $active, Membership $by): void
    {
        DB::transaction(function () use ($target, $active, $by): void {
            // Lock order: the contract first, then memberships, as ClientInvitations does.
            Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();
            [, $locked] = $this->lockActorAndTarget($by, $target, ClientPermissions::DEACTIVATE_PEOPLE);

            if ($active && $locked->left_on !== null) {
                throw new ClientAccessRefused('This person has left. Contact Southern Uniforms if they have come back.');
            }

            if ($locked->isActive() === $active) {
                return;
            }

            if ($active) {
                $this->assertMayReactivate($locked);

                if (! $locked->is_recipient && ! $locked->isActive()) {
                    app(StructureLimits::class)->assertCanAddUser((int) $locked->account_id);
                }
            }

            // Lock order, as in Leavers::mark: the person's user row, then the orders waiting on a client
            // approver (ascending id), and only then the first audited write (it takes the audit head).
            $user = $active ? null : User::query()->whereKey($locked->user_id)->lockForWrite()->firstOrFail();

            if (! $active) {
                app(OrderApprovals::class)->lockOrdersWaitingOnClient();
            }

            $locked->forceFill(['deactivated_at' => $active ? null : now()])->save();

            if ($user !== null) {
                $user->forceFill(['session_version' => $user->session_version + 1])->save();
                // Task 11C: an order that waited only on this person now waits for Southern Uniforms.
                app(OrderApprovals::class)->rerouteAllWithoutApprover();
                MainAdminAlert::afterDeactivating($locked);
            }
        });
    }

    /**
     * Reactivation needs an active account to come back to, and never makes a second main admin.
     * Locks the contract row, then the account row (the order AccountTree uses), so a deactivation
     * or an invitation in flight finishes first.
     */
    private function assertMayReactivate(Membership $locked): void
    {
        if (! AccountLock::exists((int) $locked->account_id)) {
            throw new ClientAccessRefused('This person’s account is deactivated, so they can’t be reactivated. Restore the account first.');
        }

        if ($locked->is_main_admin && Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->whereKeyNot($locked->getKey())->exists()) {
            throw new ClientAccessRefused('This contract has a new main admin, so this person can’t be reactivated as the main admin. Ask Southern Uniforms.');
        }
    }

    /**
     * The signed-in person's membership, re-read under a row lock, active, with MFA, and holding
     * the permission (or being the main admin). For use inside a transaction.
     */
    public function actor(Membership $by, ?string $permission = null, bool $mainAdminOnly = false): Membership
    {
        $fresh = $this->signedInIs($by) ? Membership::query()->whereKey($by->getKey())->lockForWrite()->first() : null;
        $this->assertMayAct($fresh, $permission, $mainAdminOnly);

        /** @var Membership $fresh */
        return $fresh;
    }

    /**
     * Locks the actor and the target in ascending id, then checks the actor may act on the target.
     * For use inside a transaction.
     *
     * @return array{Membership, Membership}
     */
    public function lockActorAndTarget(Membership $by, Membership $target, ?string $permission = null, bool $mainAdminOnly = false): array
    {
        if (! $this->signedInIs($by)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        if ($by->is($target)) {
            throw new ClientAccessRefused('You can’t change your own access.');
        }

        $locked = Membership::query()->whereKey([$by->getKey(), $target->getKey()])->orderBy('id')->lockForWrite()->get()->keyBy('id');
        $actor = $locked->get($by->getKey());
        $this->assertMayAct($actor, $permission, $mainAdminOnly);
        /** @var Membership $actor */
        $lockedTarget = $locked->get($target->getKey());

        if ($lockedTarget === null || ! $this->canSee($actor, $lockedTarget)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return [$actor, $lockedTarget];
    }

    private function signedInIs(Membership $by): bool
    {
        $user = Auth::guard(self::GUARD)->user();

        return $user instanceof User && $by->user_id === $user->getKey() && $by->contract_id === $this->context->id();
    }

    private function assertMayAct(?Membership $actor, ?string $permission, bool $mainAdminOnly): void
    {
        $user = $actor === null ? null : User::query()->find($actor->user_id);
        $allowed = $actor !== null && $actor->isActive()
            && $user !== null && $user->getAttribute('activated_at') !== null && filled($user->getAppAuthenticationSecret())
            && (! $mainAdminOnly || $actor->is_main_admin)
            && ($permission === null || $this->can($actor, $permission));

        if (! $allowed) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }

    /**
     * Locks the contract row, then the account row (the order AccountTree uses), so a deactivation
     * in flight finishes first. Refuses an account that is gone or deactivated.
     */
    private function lockAccount(int $accountId): void
    {
        if (! AccountLock::exists($accountId)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }

    private function assertAccountInSubtree(Membership $actor, int $accountId): void
    {
        if (! in_array($accountId, $this->subtreeOf($actor), true)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }

    private function assertAssignable(Membership $actor, int $roleId): ClientRole
    {
        $role = $this->assignableRoles($actor)->first(fn (ClientRole $role): bool => $role->getKey() === $roleId);

        return $role ?? throw new ClientAccessRefused('You can only give a role below your own, with permissions you hold.');
    }

    /** @return list<string> */
    private function effectiveRolePermissions(ClientRole $role): array
    {
        return array_values(array_intersect($this->ceiling(), ClientPermissions::only($role->permissions)));
    }
}
