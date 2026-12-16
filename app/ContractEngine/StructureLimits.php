<?php

namespace App\ContractEngine;

use App\Auth\ClientAccessRefused;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\Enums\ContractPartName;
use App\Models\Account;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * The contract's "Structure and limits" rules, enforced on the server. Every path that adds an
 * account, moves one, or creates (or reactivates) a person asks here first, inside its own
 * transaction. Each check takes the contract row lock before it counts, so two requests at the
 * limit run one after the other and only one gets the last place.
 *
 * - Source: the live version's snapshot, or the draft while no version is live yet (as invitations
 *   are held until the first publish). No block means no limits.
 * - A limit counts people who can sign in and are still active: not recipients, not people who
 *   have left or been deactivated. A branch is any account below the head office.
 * - Lowering a limit removes nobody. It only refuses new additions until the count drops.
 * - The "client admins may add branches" switch is stored and shown; no client-side add-branch
 *   path exists yet, so only staff add branches today (L2 enforces the switch there).
 *
 * @phpstan-type Settings array{levels: int|null, level_names: list<string>, clients_add_branches: bool, max_branches: int|null, max_users: int|null, max_users_per_branch: int|null}
 */
final class StructureLimits
{
    /** The levels a contract gets until its Levels and limits are set, as the editor shows them. */
    public const DEFAULT_LEVELS = 2;

    public const ASK = ' Ask Southern Uniforms to raise the limit.';

    public function __construct(private readonly ContractContext $context) {}

    /**
     * The settings in force for the current contract. Reads fresh data, never the builder's cache.
     *
     * @return Settings
     */
    public function settings(): array
    {
        $version = app(ContractVersions::class)->live();
        $live = $version !== null ? ($version->snapshot['parts'][ContractPartName::PeopleAccounts->value] ?? []) : [];
        $draft = ContractPart::query()->where('part', ContractPartName::PeopleAccounts->value)->first()->blocks ?? [];
        $settings = self::from($this->blockData($version !== null ? $live : $draft));

        // One answer for the levels, used by the tree, its pickers and the service: the live value, else the draft's, else the default.
        $settings['levels'] = $settings['levels'] ?? self::from($this->blockData($draft))['levels'] ?? self::DEFAULT_LEVELS;

        return $settings;
    }

    /** How many levels the account tree has now (the head office is level 1). */
    public function treeDepth(): int
    {
        return max([1, ...array_values($this->depths())]);
    }

    /**
     * @param  array<mixed>  $blocks
     * @return array<string, mixed>|null
     */
    private function blockData(array $blocks): ?array
    {
        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === StructureLimitsBlock::TYPE) {
                return (array) ($block['data'] ?? []);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $data  a block's data, or null for "no block"
     * @return Settings
     */
    public static function from(?array $data): array
    {
        $number = fn (string $key): ?int => isset($data[$key]) && is_numeric($data[$key]) && (int) $data[$key] > 0 ? (int) $data[$key] : null;
        $names = array_values(array_filter(array_map(fn (mixed $name): string => is_string($name) ? $name : '', (array) ($data['level_names'] ?? [])), fn (string $name): bool => $name !== ''));

        return [
            'levels' => $number('levels'),
            'level_names' => $names,
            'clients_add_branches' => (bool) ($data['clients_add_branches'] ?? true),
            'max_branches' => $number('max_branches'),
            'max_users' => $number('max_users'),
            'max_users_per_branch' => $number('max_users_per_branch'),
        ];
    }

    /**
     * What the contract holds against its limits, for the staff screens.
     *
     * @return array{users: int, branches: int, max_users: int|null, max_branches: int|null, users_full: bool, branches_full: bool}
     */
    public function usage(): array
    {
        $settings = $this->settings();
        $users = $this->seatsQuery()->count();
        $branches = Account::query()->whereNotNull('parent_id')->count();

        return [
            'users' => $users,
            'branches' => $branches,
            'max_users' => $settings['max_users'],
            'max_branches' => $settings['max_branches'],
            'users_full' => $settings['max_users'] !== null && $users >= $settings['max_users'],
            'branches_full' => $settings['max_branches'] !== null && $branches >= $settings['max_branches'],
        ];
    }

    /** Refuses a new account under this parent when the contract is out of levels or branches. */
    public function assertCanAddBranch(int $parentId): void
    {
        $this->lockContract();
        $settings = $this->settings();
        $depths = $this->depths();

        if ($settings['levels'] !== null && ($depths[$parentId] ?? 1) + 1 > $settings['levels']) {
            throw new AccountsRefused($this->levelsMessage($settings));
        }

        if ($settings['max_branches'] !== null && Account::query()->whereNotNull('parent_id')->count() >= $settings['max_branches']) {
            throw new AccountsRefused("This contract allows {$settings['max_branches']} branches.".self::ASK);
        }
    }

    /** True when a new account under this parent would stay inside the contract's levels (the add picker lists only such parents). */
    public function canAddUnder(int $parentId): bool
    {
        $levels = $this->settings()['levels'];

        return $levels === null || (($this->depths()[$parentId] ?? 1) + 1) <= $levels;
    }

    /** True when a move would stay inside the contract's levels (the picker lists only such targets). */
    public function canMove(int $accountId, int $newParentId): bool
    {
        try {
            $this->assertCanMove($accountId, $newParentId);
        } catch (AccountsRefused) {
            return false;
        }

        return true;
    }

    /** Refuses a move that would push the account, or anything below it, past the last level. */
    public function assertCanMove(int $accountId, int $newParentId): void
    {
        $this->lockContract();
        $settings = $this->settings();

        if ($settings['levels'] === null) {
            return;
        }

        $depths = $this->depths();
        $parents = Account::query()->pluck('parent_id', 'id')->all();
        $deepest = $depths[$accountId] ?? 1;

        foreach ($depths as $id => $depth) {
            if ($this->isBelow($id, $accountId, $parents)) {
                $deepest = max($deepest, $depth);
            }
        }

        $newDepth = ($depths[$newParentId] ?? 1) + 1 + ($deepest - ($depths[$accountId] ?? 1));

        if ($newDepth > $settings['levels']) {
            throw new AccountsRefused($this->levelsMessage($settings));
        }
    }

    /**
     * Refuses one more person who can sign in, on this account, when the contract or the account is full.
     *
     * @param  int|null  $movingMembershipId  a person already counted, who is only changing account
     */
    public function assertCanAddUser(int $accountId, ?int $movingMembershipId = null): void
    {
        $this->lockContract();
        $settings = $this->settings();

        if ($settings['max_users'] !== null && ($movingMembershipId === null) && $this->seatsQuery()->count() >= $settings['max_users']) {
            throw new ClientAccessRefused("This contract allows {$settings['max_users']} users.".self::ASK);
        }

        if ($settings['max_users_per_branch'] !== null
            && $this->seatsQuery()->where('account_id', $accountId)->when($movingMembershipId !== null, fn ($query) => $query->whereKeyNot($movingMembershipId))->count() >= $settings['max_users_per_branch']) {
            throw new ClientAccessRefused("This account allows {$settings['max_users_per_branch']} users.".self::ASK);
        }
    }

    /**
     * Active people who can sign in, in the current contract (the contract scope hides every other).
     *
     * @return Builder<Membership>
     */
    private function seatsQuery(): Builder
    {
        return Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at');
    }

    /** @return array<int, int> account id => level (the head office is 1) */
    private function depths(): array
    {
        $parents = Account::query()->pluck('parent_id', 'id')->all();
        $depths = [];

        foreach (array_keys($parents) as $id) {
            $depth = 1;
            $at = $id;

            for ($guard = 0; ($parents[$at] ?? null) !== null && $guard < 100; $guard++) {
                $at = $parents[$at];
                $depth++;
            }

            $depths[(int) $id] = $depth;
        }

        return $depths;
    }

    /** @param  array<int, int|null>  $parents */
    private function isBelow(int $id, int $ancestor, array $parents): bool
    {
        for ($at = $id, $guard = 0; $at !== null && $guard < 100; $at = $parents[$at] ?? null, $guard++) {
            if ($at === $ancestor) {
                return true;
            }
        }

        return false;
    }

    /** @param  Settings  $settings */
    private function levelsMessage(array $settings): string
    {
        return "This contract allows {$settings['levels']} levels of accounts, so nothing can go below level {$settings['levels']}.".self::ASK;
    }

    private function lockContract(): void
    {
        Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();
    }
}
