<?php

namespace App\Policies;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Models\User;

/**
 * A member's own cart in the current contract (App\Lunar\Cart\ContractCart). Allowed for an
 * activated client person with MFA whose active membership may order for themselves. Staff and
 * guests get nothing. ContractCart scopes every record to the member's own cart.
 */
class CartPolicy
{
    public function use(User $user): bool
    {
        $access = app(ClientAccess::class);
        $membership = $access->current();

        return $membership !== null && $membership->isActive()
            && $user->getAttribute('activated_at') !== null && filled($user->getAppAuthenticationSecret())
            && $access->can($membership, ClientPermissions::ORDER_OWN);
    }
}
