<?php

namespace App\Policies;

use App\Auth\ClientAccess;
use App\Models\User;

/** Client roles: only an active main admin builds them (task 4 plan, revision 2). */
class ClientRolePolicy
{
    public function viewAny(mixed $user): bool
    {
        return $this->isMainAdmin($user);
    }

    public function view(mixed $user): bool
    {
        return $this->isMainAdmin($user);
    }

    public function create(mixed $user): bool
    {
        return $this->isMainAdmin($user);
    }

    public function update(mixed $user): bool
    {
        return $this->isMainAdmin($user);
    }

    public function delete(mixed $user): bool
    {
        return $this->isMainAdmin($user);
    }

    public function deleteAny(): bool
    {
        return false;
    }

    private function isMainAdmin(mixed $user): bool
    {
        $actor = $user instanceof User ? app(ClientAccess::class)->current() : null;

        return $actor !== null && $actor->isActive() && $actor->is_main_admin;
    }
}
