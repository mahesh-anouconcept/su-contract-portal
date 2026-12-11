<?php

use App\Auth\ClientPermissions as P;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\DeliveryRules;
use App\Models\Account;
use App\Models\Contract;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    $this->world = clientWorld(published: false);
    $this->rules = app(DeliveryRules::class);
    // Head office > East (branch) and West (sub-agent) > West depot.
    $this->depot = Account::factory()->create(['name' => 'West depot', 'parent_id' => $this->world['west']->id]);
    giveAddress($this->world['main']);
    giveAddress($this->world['east']);
    giveAddress($this->world['west'], subAgent: true);
    $this->depotUser = clientMember($this->depot, $this->world['userRole']);
});

/** @return list<string> */
function choiceKeys(array $choices): array
{
    return array_map(fn ($choice) => $choice->key, $choices);
}

it('offers the person’s branch address', function () {
    publishContractVersion(contractParts(['branch']));
    actAs($this->world['eastUser']);

    $choices = $this->rules->choicesFor($this->world['eastUser']);

    expect(choiceKeys($choices))->toBe(['branch:'.$this->world['east']->id])
        ->and($choices[0]->address['line_one'])->toBe('1 East Street');
});

it('uses the nearest address up the tree when the person’s own account has none', function () {
    publishContractVersion(contractParts(['branch']));
    actAs($this->depotUser);

    expect(choiceKeys($this->rules->choicesFor($this->depotUser)))->toBe(['branch:'.$this->world['west']->id]);
});

it('offers the sub-agent’s own address, and the contract’s order decides the default', function () {
    publishContractVersion(contractParts(['sub_agent', 'branch']));
    giveAddress($this->depot);
    actAs($this->depotUser);

    expect(choiceKeys($this->rules->choicesFor($this->depotUser)))->toBe(['sub_agent:'.$this->world['west']->id, 'branch:'.$this->depot->id]);
});

it('offers nothing for a destination the person has no address for', function () {
    publishContractVersion(contractParts(['sub_agent', 'person']));
    actAs($this->world['eastUser']);

    // East is not under a sub-agent, and the person has no address yet: only "needs address".
    expect(choiceKeys($this->rules->choicesFor($this->world['eastUser'])))->toBe(['person:new'])
        ->and(fn () => $this->rules->resolve($this->world['eastUser'], 'branch:'.$this->world['east']->id))->toThrow(ContractRulesRefused::class);
});

it('resolves an allowed choice and refuses every key not on the list', function (Closure $key) {
    publishContractVersion(contractParts(['branch']));
    actAs($this->world['eastUser']);

    expect($this->rules->resolve($this->world['eastUser'], 'branch:'.$this->world['east']->id)->name)->toBe('East');
    $this->rules->resolve($this->world['eastUser'], $key->call($this));
})->with([
    'another branch' => fn () => 'branch:'.$this->world['west']->id,
    'a destination the contract does not allow' => fn () => 'sub_agent:'.$this->world['west']->id,
    'another contract’s account' => fn () => 'branch:'.inContract(Contract::factory()->create(), fn () => giveAddress(Account::factory()->create()))->id,
    'nonsense' => fn () => 'branch:1 OR 1=1',
])->throws(ContractRulesRefused::class);

it('copies the address onto the order, so later edits never change it', function () {
    publishContractVersion(contractParts(['branch']));
    actAs($this->world['eastUser']);
    $copy = $this->rules->resolve($this->world['eastUser'], 'branch:'.$this->world['east']->id)->toOrderAddress();

    giveAddress($this->world['east'], ['address_line_one' => '99 New Road']);

    expect($copy)->toMatchArray(['type' => 'shipping', 'first_name' => 'Store manager', 'company_name' => 'East', 'line_one' => '1 East Street', 'city' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150']);
});

it('reads an order’s own version when one is given, not the live one', function () {
    $v1 = publishContractVersion(contractParts(['branch']));
    publishContractVersion(contractParts(['sub_agent']));
    actAs($this->depotUser);

    expect(choiceKeys($this->rules->choicesFor($this->depotUser)))->toBe(['sub_agent:'.$this->world['west']->id])
        ->and(choiceKeys($this->rules->choicesFor($this->depotUser, $v1)))->toBe(['branch:'.$this->world['west']->id]);
});

describe('ordering for someone else', function () {
    it('ships to the wearer’s allowed address', function () {
        publishContractVersion(contractParts(['branch']));
        $this->world['branchAdminRole']->forceFill(['permissions' => [...$this->world['branchAdminRole']->permissions, P::ORDER_FOR_OTHERS]])->save();
        actAs($this->world['eastAdmin']);

        expect(choiceKeys($this->rules->choicesFor($this->world['eastUser'])))->toBe(['branch:'.$this->world['east']->id])
            ->and(fn () => $this->rules->resolve($this->world['eastUser'], 'branch:'.$this->world['main']->id))->toThrow(ContractRulesRefused::class);
    });

    it('refuses without "order for others", for people outside the subtree, peers and deactivated wearers', function (Closure $setup) {
        publishContractVersion(contractParts(['branch']));
        [$orderer, $wearer] = $setup->call($this);
        actAs($orderer);

        $this->rules->choicesFor($wearer);
    })->with([
        'no permission' => fn () => [$this->world['eastAdmin'], $this->world['eastUser']],
        'another branch' => function () {
            $this->world['branchAdminRole']->forceFill(['permissions' => [P::ORDER_FOR_OTHERS]])->save();

            return [$this->world['eastAdmin'], $this->world['westUser']];
        },
        'a peer' => function () {
            $this->world['userRole']->forceFill(['permissions' => [P::ORDER_OWN, P::ORDER_FOR_OTHERS]])->save();
            $peer = clientMember($this->world['east'], $this->world['userRole']);

            return [$peer, $this->world['eastUser']];
        },
        'a deactivated wearer' => function () {
            $this->world['branchAdminRole']->forceFill(['permissions' => [P::ORDER_FOR_OTHERS]])->save();
            $this->world['eastUser']->forceFill(['deactivated_at' => now()])->save();

            return [$this->world['eastAdmin'], $this->world['eastUser']];
        },
        'a person who may not order for themselves' => function () {
            $this->world['userRole']->forceFill(['permissions' => []])->save();

            return [$this->world['eastUser'], $this->world['eastUser']];
        },
    ])->throws(AuthorizationException::class);

    it('refuses a wearer from another contract', function () {
        publishContractVersion(contractParts(['branch']));
        $foreign = inContract(Contract::factory()->create(), fn () => clientMember(Account::factory()->create(), null, mainAdmin: true));
        actAs($this->world['owner']);

        $this->rules->choicesFor($foreign);
    })->throws(AuthorizationException::class);
});

it('refuses guests and staff, and a contract with no live version', function () {
    publishContractVersion(contractParts(['branch']), on: now('Australia/Sydney')->addDays(3)->toDateString());
    expect(fn () => $this->rules->choicesFor($this->world['eastUser']))->toThrow(AuthorizationException::class);

    signedIn(superAdmin());
    expect(fn () => $this->rules->choicesFor($this->world['eastUser']))->toThrow(AuthorizationException::class);

    // With no version in force, clients hold no permissions at all (deny by default).
    actAs($this->world['eastUser']);
    expect(fn () => $this->rules->choicesFor($this->world['eastUser']))->toThrow(AuthorizationException::class);
});
