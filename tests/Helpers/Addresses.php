<?php

use App\Models\Account;

/**
 * Sets an account's delivery address directly through the audited model, in the current contract.
 *
 * @param  array<string, mixed>  $overrides
 */
function giveAddress(Account $account, array $overrides = [], bool $subAgent = false): Account
{
    $account->forceFill([
        'is_sub_agent' => $subAgent,
        'address_recipient' => 'Store manager',
        'address_line_one' => '1 '.$account->name.' Street',
        'address_suburb' => 'Parramatta',
        'address_state' => 'NSW',
        'address_postcode' => '2150',
        ...$overrides,
    ])->save();

    return $account;
}
