<?php

namespace App\Policies;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\ContractEngine\ContractVersions;
use App\Models\Membership;
use App\Models\User;
use App\Orders\WhoMayOrder;

/**
 * A member's own cart in the current contract (App\Lunar\Cart\ContractCart). Allowed for an
 * activated client person with MFA whose role and contract's who-can-order rule give them a way
 * to order (WhoMayOrder::mayUseCart). Staff and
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
            && self::contractAllowsOrdering($access, $membership);
    }

    /**
     * The live version's who-can-order rule gives this person a way to order. With no live version
     * there is no ceiling either, so ClientAccess::can() has already refused: checkout then says
     * the contract is not ready.
     */
    private static function contractAllowsOrdering(ClientAccess $access, Membership $membership): bool
    {
        $version = app(ContractVersions::class)->live();

        return $version === null
            ? $access->can($membership, ClientPermissions::ORDER_OWN)
            : app(WhoMayOrder::class)->mayUseCart($membership, $version);
    }
}
