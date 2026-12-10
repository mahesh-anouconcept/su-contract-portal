<?php

namespace App\ContractEngine;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Enums\DeliveryDestination;
use App\Models\Account;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\PersonAddress;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Where an order may go. The contract version's Delivery block lists the allowed destinations
 * in order (the first is the default); each is turned into a real address for the wearer:
 * - branch: the nearest account up the wearer's tree (their own first) that has an address;
 * - sub-agent: the nearest sub-agent account up the tree, if it has an address;
 * - person: the wearer's own default address (12D). If they have none, the choice is "needs
 *   address" when the orderer may edit the wearer's address (themselves, or an admin above them
 *   with the address permission), and the order is refused when they may not.
 *
 * The browser only ever sends back a choice key; resolve() refuses any key not on the list.
 * Checkout (13A) and order changes (16, with the order's own version) call this.
 */
final class DeliveryRules
{
    public function __construct(
        private readonly ClientAccess $access,
        private readonly ContractVersions $versions,
        private readonly PersonAddresses $addresses,
    ) {}

    /**
     * The addresses the signed-in person may send an order for $wearer to.
     *
     * @return list<DeliveryChoice>
     */
    public function choicesFor(Membership $wearer, ?ContractVersion $version = null): array
    {
        $wearer = $this->assertMayOrderFor($wearer);
        $version ??= $this->versions->live() ?? throw new ContractRulesRefused('Your contract isn’t ready for orders yet.');
        $accounts = Account::query()->get()->keyBy('id');
        $choices = [];
        $noAddress = false;
        $destinations = ContractSnapshot::deliveryDestinations($version->snapshot);
        $home = PersonAddress::query()->where('membership_id', $wearer->id)->orderByDesc('is_default')->orderBy('id')->first();

        foreach ($destinations as $destination) {
            if ($destination === DeliveryDestination::Person) {
                $name = (string) $wearer->user?->name;

                if ($home === null) {
                    $orderer = $this->access->current();

                    if ($orderer === null || ! $this->addresses->maySee($wearer, $orderer)) {
                        $noAddress = true;

                        continue;
                    }
                }

                $choice = $home === null ? DeliveryChoice::needsAddress($name) : DeliveryChoice::forPerson($home, $name);
                $orderer ??= $this->access->current();

                if ($home !== null && ($orderer === null || ! $this->addresses->maySee($wearer, $orderer))) {
                    $choice = $choice->mask();
                }

                $choices[] = ['account' => 0, 'choice' => $choice];

                continue;
            }

            $account = match ($destination) {
                DeliveryDestination::Branch => $this->nearest($accounts, $wearer->account_id, fn (Account $account): bool => $account->hasAddress()),
                default => $this->nearest($accounts, $wearer->account_id, fn (Account $account): bool => $account->is_sub_agent),
            };

            if ($account !== null && $account->hasAddress() && ! in_array($account->id, array_column($choices, 'account'), true)) {
                $choices[] = ['account' => $account->id, 'choice' => DeliveryChoice::forAccount($destination, $account)];
            }
        }

        if ($choices === [] && $noAddress) {
            throw new ContractRulesRefused('This person has no delivery address. Ask an admin to add one.');
        }

        return array_column($choices, 'choice');
    }

    /**
     * Saves the wearer's first address, for checkout's inline form, and returns the choice it
     * makes. Goes through PersonAddresses (validation, permission, locks, audit). Only allowed
     * while the wearer has no address and the contract delivers to people's own addresses.
     *
     * @param  array<mixed>  $input  PersonAddress::FIELDS
     */
    public function saveAddress(Membership $wearer, array $input, ?ContractVersion $version = null): DeliveryChoice
    {
        $wearer = $this->assertMayOrderFor($wearer);
        $needed = array_filter($this->choicesFor($wearer, $version), fn (DeliveryChoice $choice): bool => $choice->needsAddress);
        $orderer = $this->access->current();

        if ($needed === [] || $orderer === null) {
            throw new ContractRulesRefused('This person doesn’t need a delivery address added.');
        }

        $row = $this->addresses->save($wearer, null, [...$input, 'is_default' => true], $orderer, firstOnly: true);

        return $this->resolve($wearer, 'person:'.$row->id, $version);
    }

    /** The allowed choice with this key, or refused: a forged or stale key never reaches an order. */
    public function resolve(Membership $wearer, string $key, ?ContractVersion $version = null): DeliveryChoice
    {
        foreach ($this->choicesFor($wearer, $version) as $choice) {
            if (! $choice->needsAddress && hash_equals($choice->key, $key)) {
                return $choice;
            }
        }

        throw new ContractRulesRefused('Choose one of the delivery addresses your contract allows.');
    }

    /**
     * The signed-in person may order for themselves, or for someone they can see (see down,
     * never sideways) if they may order for others. Returns the wearer re-read in this contract.
     */
    private function assertMayOrderFor(Membership $wearer): Membership
    {
        $orderer = $this->access->current();
        $fresh = Membership::query()->whereKey($wearer->getKey())->first();

        $allowed = $orderer !== null && $fresh !== null && $fresh->isActive() && match (true) {
            $orderer->is($fresh) => $this->access->can($orderer, ClientPermissions::ORDER_OWN),
            default => $this->access->can($orderer, ClientPermissions::ORDER_FOR_OTHERS) && $this->access->canSee($orderer, $fresh),
        };

        if (! $allowed) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        /** @var Membership $fresh */
        return $fresh;
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @param  callable(Account): bool  $matches
     */
    private function nearest(Collection $accounts, int $from, callable $matches): ?Account
    {
        $seen = [];

        for ($account = $accounts->get($from); $account !== null && ! isset($seen[$account->id]); $account = $account->parent_id === null ? null : $accounts->get($account->parent_id)) {
            if ($matches($account)) {
                return $account;
            }

            $seen[$account->id] = true;
        }

        return null;
    }
}
