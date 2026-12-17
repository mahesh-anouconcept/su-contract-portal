<?php

use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\User;

/** A "Structure and limits" block's data, with no limits unless given. Who signs in and orders is "Both", as in builderBlocks(). */
function limitsBlock(array $over = []): array
{
    return ['levels' => 5, 'level_names' => [], 'clients_add_branches' => true, 'max_branches' => null, 'max_users' => null, 'max_users_per_branch' => null, 'who_orders' => 'both', ...$over];
}

/** Saves the block into the draft of the current contract (no version yet), or publishes it as a live version. */
function setLimits(array $over, bool $publish = false): void
{
    $blocks = [...builderBlocks()['people_accounts'], ['type' => 'structure_limits', 'data' => limitsBlock($over)]];

    if ($publish) {
        publishContractVersion(['people_accounts' => $blocks, ...contractParts()], withDefaults: true);

        return;
    }

    saveBuilderPart('people_accounts', $blocks, builderStaff());
}

/** Adds one active person who can sign in, straight to the table (not through the engine, so no limit applies). */
function seat(Account $account, array $attributes = []): Membership
{
    $user = User::factory()->create();
    $membership = new Membership;
    $membership->forceFill(['user_id' => $user->getKey(), 'account_id' => $account->getKey(), 'client_role_id' => limitRole()->getKey(), ...$attributes])->save();

    return $membership;
}

function limitRole(): ClientRole
{
    return ClientRole::query()->where('level', 10)->first() ?? ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
}
