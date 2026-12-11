<?php

namespace App\ContractEngine;

use App\Models\Account;
use App\Models\Contract;
use App\Support\ContractContext;

/**
 * The one way to attach something to accounts (a person, an allowance rule) safely: lock the contract
 * row, then the account rows in ascending id, inside the caller's transaction. The same order
 * AccountTree uses, so an account deactivated or moved in flight finishes first and the attach then
 * sees the account gone, instead of landing on it. Accounts of other contracts are invisible (the
 * contract scope), so they are never found.
 */
final class AccountLock
{
    /**
     * @param  list<int>  $accountIds
     * @return list<int> the ids of those accounts that exist (active, in this contract), now locked
     */
    public static function lock(array $accountIds): array
    {
        Contract::query()->whereKey(app(ContractContext::class)->id())->lockForWrite()->firstOrFail();

        $ids = array_values(array_unique($accountIds));
        sort($ids);

        return Account::query()->whereKey($ids)->orderBy('id')->lockForWrite()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /** One account: is it an active account of this contract? Locks it when it is. */
    public static function exists(int $accountId): bool
    {
        return self::lock([$accountId]) !== [];
    }
}
