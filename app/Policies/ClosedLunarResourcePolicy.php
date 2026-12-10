<?php

declare(strict_types=1);

namespace App\Policies;

/**
 * The policy of every Lunar resource's model until a later task audits that resource's writes and
 * opens it with its own Shield policy. Everything is refused. The panel's strict authorization
 * needs a policy for each model it checks; without this one, a check would fail with an error
 * instead of a refusal.
 */
class ClosedLunarResourcePolicy
{
    public function viewAny(): bool
    {
        return false;
    }

    public function view(): bool
    {
        return false;
    }

    public function create(): bool
    {
        return false;
    }

    public function update(): bool
    {
        return false;
    }

    public function delete(): bool
    {
        return false;
    }

    public function deleteAny(): bool
    {
        return false;
    }
}
