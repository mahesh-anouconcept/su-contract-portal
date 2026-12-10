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
 * - person: the wearer's own default address (12D). A contract that lists it blocks ordering for
 *   anyone with no address, on the server, until one is added.
 *
 * The browser only ever sends back a choice key; resolve() refuses any key not on the list.
 * Checkout (13A) and order changes (16, with the order's own version) call this.
 */
final class DeliveryRules
{
    public function __construct(private readonly ClientAccess $access, private readonly ContractVersions $versions) {}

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
        $destinations = ContractSnapshot::deliveryDestinations($version->snapshot);
        $home = PersonAddress::query()->where('membership_id', $wearer->id)->orderByDesc('is_default')->orderBy('id')->first();

        foreach ($destinations as $destination) {
            if ($destination === DeliveryDestination::Person) {
                $home ??= throw new ContractRulesRefused('A delivery address must be added before ordering. This contract sends orders to people’s own addresses.');
                $choices[] = ['account' => 0, 'choice' => DeliveryChoice::forPerson($home, (string) $wearer->user?->name)];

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

        return array_column($choices, 'choice');
    }

    /** The allowed choice with this key, or refused: a forged or stale key never reaches an order. */
    public function resolve(Membership $wearer, string $key, ?ContractVersion $version = null): DeliveryChoice
    {
        foreach ($this->choicesFor($wearer, $version) as $choice) {
            if (hash_equals($choice->key, $key)) {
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
