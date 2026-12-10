<?php

namespace App\Filament\Client\Pages\Concerns;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Models\Membership;

/**
 * Who may use the shop screens: an active member whose role lets them order, for themselves or
 * for others. Every shop screen and every action on it checks this again on the server; the
 * services (ContractCart, Checkout) check the exact permission for what they do.
 */
trait ChecksShopAccess
{
    public static function canAccess(): bool
    {
        $access = app(ClientAccess::class);
        $me = $access->current();

        return $me !== null && $me->isActive()
            && ($access->can($me, ClientPermissions::ORDER_OWN) || $access->can($me, ClientPermissions::ORDER_FOR_OTHERS));
    }

    protected static function me(): ?Membership
    {
        return app(ClientAccess::class)->current();
    }
}
