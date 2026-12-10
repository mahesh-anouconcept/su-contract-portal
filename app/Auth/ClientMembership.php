<?php

namespace App\Auth;

use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\Scopes\ContractScope;
use App\Models\User;

/**
 * Finds a client person's contract before any contract context exists (at sign-in and at the start
 * of every client request). The one place that reads memberships outside the contract scope: it
 * only ever looks up the signed-in person's own row, by user id.
 */
final class ClientMembership
{
    /** Contracts whose portal is open to their people. */
    public const OPEN = [ContractStatus::Live, ContractStatus::Ending];

    public static function of(User $user): ?Membership
    {
        return Membership::withoutGlobalScope(ContractScope::class)->where('user_id', $user->getKey())->first();
    }

    /** Does this person hold an active membership in this contract? */
    public static function isActiveIn(User $user, int $contractId): bool
    {
        return Membership::withoutGlobalScope(ContractScope::class)
            ->where('user_id', $user->getKey())
            ->where('contract_id', $contractId)
            ->whereNull('deactivated_at')
            ->exists();
    }

    /** The person's contract, if they are activated, their membership is active and the contract is open. */
    public static function openContractOf(mixed $person): ?Contract
    {
        if (! $person instanceof User || ! $person->exists || $person->getAttribute('activated_at') === null) {
            return null;
        }

        $membership = self::of($person);
        // A recipient never signs in, whatever else is true of their row.
        $contract = $membership !== null && ! $membership->is_recipient && $membership->isActive() ? Contract::query()->find($membership->contract_id) : null;

        return $contract !== null && in_array($contract->status, self::OPEN, true) ? $contract : null;
    }
}
