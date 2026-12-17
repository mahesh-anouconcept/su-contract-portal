<?php

namespace App\Lunar\Staff;

use App\Auth\StaffContracts;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductGroup;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only way staff group a contract's products (Tops, Bottoms, Footwear). A group belongs to one contract; the same product can be in
 * different groups on two contracts. Every call checks the permission, works inside the named contract, and writes through audited models
 * in one transaction. A group that still holds products cannot be removed.
 */
final class ContractProductGroups
{
    use ActsAsStaff;

    public const PERMISSION = 'Update:ContractProduct';

    public function __construct(private readonly ContractContext $context) {}

    /**
     * The contract's groups in order, each with how many products use it.
     *
     * @return list<array{id: int, name: string, position: int, products: int}>
     */
    public function all(Contract $contract): array
    {
        $this->actor('ViewAny:ContractCatalogue');

        return $this->inContract($contract, function (): array {
            $used = ContractProduct::query()->whereNotNull('contract_product_group_id')->pluck('contract_product_group_id')->countBy();

            return ContractProductGroup::query()->orderBy('position')->orderBy('id')->get()
                ->map(fn (ContractProductGroup $group): array => ['id' => (int) $group->getKey(), 'name' => $group->name, 'position' => $group->position, 'products' => (int) ($used[$group->getKey()] ?? 0)])->values()->all();
        });
    }

    /** @return array<int, int|null> product id => group id, for the products the contract sells */
    public function assignments(Contract $contract): array
    {
        $this->actor('ViewAny:ContractCatalogue');

        return $this->inContract($contract, function (): array {
            $out = [];

            foreach (ContractProduct::query()->get(['product_id', 'contract_product_group_id']) as $row) {
                $out[(int) $row->product_id] = $row->contract_product_group_id === null ? null : (int) $row->contract_product_group_id;
            }

            return $out;
        });
    }

    public function add(Contract $contract, string $name): ContractProductGroup
    {
        $this->actor(self::PERMISSION);
        $name = $this->cleanName($name);

        return $this->inContract($contract, function () use ($name): ContractProductGroup {
            $this->assertFree($name);
            $group = new ContractProductGroup;
            $group->forceFill(['name' => $name, 'position' => (int) ContractProductGroup::query()->max('position') + 1])->save();

            return $group;
        }, lock: true);
    }

    public function rename(Contract $contract, int $groupId, string $name): void
    {
        $this->actor(self::PERMISSION);
        $name = $this->cleanName($name);

        $this->inContract($contract, function () use ($groupId, $name): void {
            $group = ContractProductGroup::query()->whereKey($groupId)->lockForWrite()->firstOrFail();
            $this->assertFree($name, (int) $group->getKey());
            $group->forceFill(['name' => $name])->save();
        }, lock: true);
    }

    /** Moves a group one place up (-1) or down (1). */
    public function move(Contract $contract, int $groupId, int $by): void
    {
        $this->actor(self::PERMISSION);

        $this->inContract($contract, function () use ($groupId, $by): void {
            $groups = ContractProductGroup::query()->orderBy('position')->orderBy('id')->lockForWrite()->get()->values();
            $at = $groups->search(fn (ContractProductGroup $group): bool => $group->getKey() === $groupId);

            if ($at === false) {
                throw ValidationException::withMessages(['group' => 'This group is not in this contract.']);
            }

            $to = $at + ($by < 0 ? -1 : 1);

            if (! isset($groups[$to])) {
                return;
            }

            $order = $groups->all();
            [$order[$at], $order[$to]] = [$order[$to], $order[$at]];

            foreach (array_values($order) as $position => $group) {
                $group->position === $position + 1 || $group->forceFill(['position' => $position + 1])->save();
            }
        }, lock: true);
    }

    /** Removes a group nobody uses. A group that still holds products is refused with the reason. */
    public function remove(Contract $contract, int $groupId): void
    {
        $this->actor(self::PERMISSION);

        $this->inContract($contract, function () use ($groupId): void {
            $group = ContractProductGroup::query()->whereKey($groupId)->lockForWrite()->firstOrFail();
            $used = ContractProduct::query()->where('contract_product_group_id', $group->getKey())->count();

            if ($used > 0) {
                throw ValidationException::withMessages(['group' => 'This group still holds '.$used.($used === 1 ? ' product' : ' products').'. Move them to another group first.']);
            }

            $group->delete();
        }, lock: true);
    }

    /**
     * Puts products of this contract in one of its groups, or in none (null). A product or group of another contract is refused.
     *
     * @param  list<int>  $productIds
     */
    public function assign(Contract $contract, array $productIds, ?int $groupId, ?string $reason = null): void
    {
        $this->actor(self::PERMISSION);
        $ids = array_values(array_unique(array_map('intval', $productIds)));

        $this->inContract($contract, function () use ($ids, $groupId, $reason): void {
            $group = $groupId === null ? null : ContractProductGroup::query()->whereKey($groupId)->firstOrFail();
            $rows = ContractProduct::query()->whereIn('product_id', $ids)->lockForWrite()->get();

            if ($rows->count() !== count($ids)) {
                throw ValidationException::withMessages(['products' => 'Each product must be one this contract sells.']);
            }

            foreach ($rows as $row) {
                if ($row->contract_product_group_id === $group?->getKey()) {
                    continue;
                }

                $row->changeReason = $reason;
                $row->forceFill(['contract_product_group_id' => $group?->getKey()])->save();
            }
        }, lock: true);
    }

    private function cleanName(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Give the group a name of up to 60 characters.']);
        }

        return $name;
    }

    private function assertFree(string $name, ?int $ignore = null): void
    {
        $taken = ContractProductGroup::query()->when($ignore !== null, fn ($query) => $query->whereKeyNot($ignore))->pluck('name');

        if ($taken->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name))) {
            throw ValidationException::withMessages(['name' => 'Another group already has this name.']);
        }
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function inContract(Contract $contract, \Closure $work, bool $lock = false): mixed
    {
        return DB::transaction(function () use ($contract, $work, $lock): mixed {
            $query = StaffContracts::query()->whereKey($contract->getKey());
            $fresh = ($lock ? $query->lockForWrite() : $query)->firstOrFail();

            return $this->context->run($fresh, $work);
        });
    }
}
