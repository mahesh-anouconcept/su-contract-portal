<?php

namespace App\ContractEngine;

use App\Models\Account;
use App\Models\AllowanceRule;
use App\Models\Contract;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Lunar\Admin\Models\Staff;

/**
 * A contract's accounts as a tree: one head office at the top, branches below it. Southern Uniforms
 * staff add, rename, move and deactivate branches. Every write checks the permission again, locks
 * the contract (so two moves can't make a loop together) and goes through the audited Account model.
 * The head office is made with the contract and is never moved or deactivated.
 */
final class AccountTree
{
    public const CREATE_PERMISSION = 'Create:Account';

    public const UPDATE_PERMISSION = 'Update:Account';

    public const HEAD_OFFICE = 'Head office';

    /** Makes a new contract's head office. The caller has already checked the right to create the contract. */
    public function createHeadOffice(Contract $contract): Account
    {
        return app(ContractContext::class)->run($contract, function (): Account {
            $account = new Account(['name' => self::HEAD_OFFICE]);
            $account->save();

            return $account;
        });
    }

    public function addBranch(int $parentId, string $name, Staff $by): Account
    {
        $name = self::name($name);

        return DB::transaction(function () use ($parentId, $name, $by): Account {
            StaffActor::require($by, self::CREATE_PERMISSION);
            $this->lockContract();
            $parent = $this->find($parentId, 'Choose one of this contract’s accounts to add the branch under.');
            app(StructureLimits::class)->assertCanAddBranch($parent->getKey());

            $account = new Account(['name' => $name, 'parent_id' => $parent->getKey()]);
            $account->save();

            return $account;
        });
    }

    public function rename(int $accountId, string $name, Staff $by): Account
    {
        $name = self::name($name);

        return DB::transaction(function () use ($accountId, $name, $by): Account {
            StaffActor::require($by, self::UPDATE_PERMISSION);
            $this->lockContract();
            $account = $this->find($accountId);
            $account->forceFill(['name' => $name])->save();

            return $account;
        });
    }

    public function move(int $accountId, int $newParentId, Staff $by): Account
    {
        return DB::transaction(function () use ($accountId, $newParentId, $by): Account {
            StaffActor::require($by, self::UPDATE_PERMISSION);
            $this->lockContract();
            $account = $this->find($accountId);
            $parent = $this->find($newParentId, 'Choose one of this contract’s accounts to move it under.');

            if ($account->parent_id === null) {
                throw new AccountsRefused('The head office stays at the top. It can’t be moved.');
            }

            if (in_array($parent->getKey(), $this->subtreeIds($account), true)) {
                throw new AccountsRefused('An account can’t be moved under itself or under one of its own branches.');
            }

            if ($account->parent_id !== $parent->getKey()) {
                app(StructureLimits::class)->assertCanMove($account->getKey(), $parent->getKey());
                $account->forceFill(['parent_id' => $parent->getKey()])->save();
            }

            return $account;
        });
    }

    /** Deactivate (soft delete) a branch with no branches or active people under it. It can be restored from the recycle bin. */
    public function deactivate(int $accountId, Staff $by): void
    {
        DB::transaction(function () use ($accountId, $by): void {
            StaffActor::require($by, self::UPDATE_PERMISSION);
            $this->lockContract();
            $account = $this->find($accountId);

            if ($account->parent_id === null) {
                throw new AccountsRefused('The head office can’t be deactivated.');
            }

            if (Account::query()->where('parent_id', $account->getKey())->exists()) {
                throw new AccountsRefused('This account still has branches under it. Move or deactivate them first.');
            }

            if (Membership::query()->where('account_id', $account->getKey())->whereNull('left_on')->whereNull('deactivated_at')->exists()) {
                throw new AccountsRefused('People still belong to this account. Move them to another account first.');
            }

            if (AllowanceRule::query()->where('account_id', $account->getKey())->exists()) {
                throw new AccountsRefused('An allowance rule still points at this account. Remove the rule or move it to another account first.');
            }

            $account->delete();
        });
    }

    /**
     * The accounts an account may move under: every active account of the contract except itself and
     * everything below it.
     *
     * @return array<int, string> id => path
     */
    public function moveTargets(int $accountId): array
    {
        $account = $this->find($accountId);
        $excluded = $this->subtreeIds($account);

        $limits = app(StructureLimits::class);

        return collect($this->paths())->except($excluded)->filter(fn (string $path, int $id): bool => $limits->canMove($accountId, $id))->all();
    }

    /**
     * The accounts a new account can be added under without passing the contract's levels.
     *
     * @return array<int, string> id => path
     */
    public function addTargets(): array
    {
        $limits = app(StructureLimits::class);

        return collect($this->paths())->filter(fn (string $path, int $id): bool => $limits->canAddUnder($id))->all();
    }

    /**
     * Every active account of the current contract with its path from the top, for example
     * "Head office › East › Store 3", in path order.
     *
     * @return array<int, string> id => path
     */
    public function paths(): array
    {
        $rows = Account::query()->orderBy('name')->get(['id', 'name', 'parent_id'])->keyBy('id');
        $paths = [];

        foreach ($rows as $row) {
            $parts = [];
            $seen = [];

            for ($at = $row; $at !== null && ! isset($seen[$at->id]); $at = $rows->get($at->parent_id)) {
                $seen[$at->id] = true;
                array_unshift($parts, $at->name);
            }

            $paths[$row->id] = implode(' › ', $parts);
        }

        asort($paths, SORT_NATURAL | SORT_FLAG_CASE);

        return $paths;
    }

    /** May people sign in under this account? No when the account, or one above it, is a sub-agent (its customers are recipients). */
    public function allowsSignIn(int $accountId): bool
    {
        $accounts = Account::query()->get(['id', 'parent_id', 'is_sub_agent'])->keyBy('id');
        $seen = [];

        for ($account = $accounts->get($accountId); $account !== null && ! in_array($account->id, $seen, true); $account = $accounts->get($account->parent_id)) {
            if ($account->is_sub_agent) {
                return false;
            }

            $seen[] = $account->id;
        }

        return true;
    }

    /** The head office of the current contract: the account with no parent. */
    public function headOffice(): ?Account
    {
        return Account::query()->whereNull('parent_id')->orderBy('id')->first();
    }

    /** @return list<int> the account's id and every id below it */
    private function subtreeIds(Account $account): array
    {
        $ids = [(int) $account->getKey()];
        $frontier = $ids;

        while ($frontier !== []) {
            $frontier = Account::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn (mixed $id): int => (int) $id)->diff($ids)->values()->all();
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }

    /** Serialises writes to one contract's tree. The contract context was set by the screen or caller. */
    private function lockContract(): void
    {
        Contract::query()->whereKey(app(ContractContext::class)->id())->lockForWrite()->firstOrFail();
    }

    /** The account in the current contract (the contract scope hides every other contract's), or a refusal. */
    private function find(int $id, string $message = 'That account isn’t in this contract.'): Account
    {
        return Account::query()->whereKey($id)->lockForWrite()->first() ?? throw new AccountsRefused($message);
    }

    private static function name(string $name): string
    {
        $plain = ContractSnapshot::plain($name);

        return (string) Validator::make(['name' => $plain], ['name' => ['required', 'string', 'max:100']])->validate()['name'];
    }
}
