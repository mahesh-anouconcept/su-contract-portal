<?php

namespace App\Policies;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Models\Membership;
use App\Models\User;

/**
 * Client people, as client admins see them in the client panel. Staff get nothing here yet (the
 * staff people directory is task 11A). Every action applies the rules again in ClientAccess.
 */
class MembershipPolicy
{
    public function viewAny(mixed $user): bool
    {
        return $this->can($user, ClientPermissions::VIEW_PEOPLE);
    }

    public function view(mixed $user, Membership $membership): bool
    {
        $actor = $this->actor($user);

        return $actor !== null && $this->can($user, ClientPermissions::VIEW_PEOPLE) && app(ClientAccess::class)->canSee($actor, $membership);
    }

    public function create(mixed $user): bool
    {
        return $this->can($user, ClientPermissions::INVITE_PEOPLE);
    }

    public function update(mixed $user, Membership $membership): bool
    {
        $actor = $this->actor($user);

        return $actor !== null && app(ClientAccess::class)->canSee($actor, $membership)
            && ($this->can($user, ClientPermissions::ASSIGN_ROLES) || $this->can($user, ClientPermissions::DEACTIVATE_PEOPLE));
    }

    public function delete(): bool
    {
        return false;
    }

    public function deleteAny(): bool
    {
        return false;
    }

    private function actor(mixed $user): ?Membership
    {
        return $user instanceof User ? app(ClientAccess::class)->current() : null;
    }

    private function can(mixed $user, string $permission): bool
    {
        $actor = $this->actor($user);

        return $actor !== null && app(ClientAccess::class)->can($actor, $permission);
    }
}
