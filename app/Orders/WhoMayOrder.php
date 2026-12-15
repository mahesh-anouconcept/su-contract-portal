<?php

namespace App\Orders;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\WhoOrders;
use App\Models\ContractVersion;
use App\Models\Membership;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The one server rule for who may order. It runs, in this order:
 *
 * 0. the contract is open for orders today (OrderingWindow: start and end dates, paused, ended);
 * 1. the contract's `who_can_order` block (read through OrderRules): people order for themselves,
 *    admins order for others, or both;
 * 2. the access ceiling and the person's role (ClientAccess::can applies both);
 * 3. for another person's order, that the buyer can see the wearer (down the tree, never sideways).
 *
 * Cart add, checkout, bulk orders, recipients and submission all call it, so no entry point can
 * skip a step. Every refusal is a refusal: a missing or unknown block value refuses too.
 */
final class WhoMayOrder
{
    public function __construct(private readonly ClientAccess $access, private readonly OrderingWindow $window) {}

    /** May this person start a cart at all? They need a way to order that the block allows: the
     * own-order permission under people, the for-others permission under others, either under both. */
    public function mayUseCart(Membership $person, ContractVersion $version): bool
    {
        if ($this->window->closedReason() !== null) {
            return false;
        }

        try {
            $who = OrderRules::whoOrders($version);
        } catch (ContractRulesRefused) {
            return false;
        }

        $own = $this->access->can($person, ClientPermissions::ORDER_OWN);
        $others = $this->access->can($person, ClientPermissions::ORDER_FOR_OTHERS);

        return match ($who) {
            WhoOrders::People => $own,
            WhoOrders::Others => $others,
            WhoOrders::Both => $own || $others,
        };
    }

    /**
     * Which kinds of order the block allows, for screens that offer choices. A missing or damaged block
     * allows neither. This only decides what a screen offers: the server still refuses through assertMayOrder.
     *
     * @return array{own: bool, others: bool}
     */
    public function kindsAllowedBy(?ContractVersion $version): array
    {
        try {
            $who = $version === null ? null : OrderRules::whoOrders($version);
        } catch (ContractRulesRefused) {
            $who = null;
        }

        return ['own' => $who === WhoOrders::People || $who === WhoOrders::Both, 'others' => $who === WhoOrders::Others || $who === WhoOrders::Both];
    }

    /**
     * The kinds of order this person is offered: what the block allows, narrowed to the permission each
     * kind needs. For screens only: the server still refuses through assertMayOrder.
     *
     * @return array{own: bool, others: bool}
     */
    public function kindsOpenTo(Membership $person, ?ContractVersion $version): array
    {
        $allowed = $this->kindsAllowedBy($version);

        if ($this->window->closedReason() !== null) {
            return ['own' => false, 'others' => false];
        }

        return [
            'own' => $allowed['own'] && $this->access->can($person, ClientPermissions::ORDER_OWN),
            'others' => $allowed['others'] && $this->access->can($person, ClientPermissions::ORDER_FOR_OTHERS),
        ];
    }

    /**
     * @throws OrderRefused when the contract does not allow this kind of order, or the block is damaged
     * @throws AuthorizationException when the person's role (or reach) does not allow it
     */
    public function assertMayOrder(Membership $buyer, Membership $wearer, ContractVersion $version): void
    {
        $ownOrder = $buyer->is($wearer);
        $this->assertBlockAllows($version, forOthers: ! $ownOrder);

        $allowed = $ownOrder
            ? $this->access->can($buyer, ClientPermissions::ORDER_OWN)
            : $wearer->isActive() && $this->access->can($buyer, ClientPermissions::ORDER_FOR_OTHERS) && $this->access->canSee($buyer, $wearer);

        if (! $allowed) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }

    /**
     * Step 1 alone: for entry points that act for others in general (bulk orders, adding recipients).
     *
     * @throws OrderRefused
     */
    public function assertBlockAllows(ContractVersion $version, bool $forOthers): void
    {
        $this->window->assertOpen();

        try {
            $who = OrderRules::whoOrders($version);
        } catch (ContractRulesRefused $damaged) {
            throw new OrderRefused($damaged->getMessage(), previous: $damaged);
        }

        if ($forOthers && $who === WhoOrders::People) {
            throw new OrderRefused('This contract only lets people order for themselves.');
        }

        if (! $forOthers && $who === WhoOrders::Others) {
            throw new OrderRefused('This contract only lets admins order for other people.');
        }
    }
}
