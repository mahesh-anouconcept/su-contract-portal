<?php

namespace App\Models\Concerns;

use App\Exceptions\ContractMismatch;
use App\Models\Collections\ContractCollection;
use App\Support\ContractContext;

/**
 * Eloquent reloads (fresh, refresh, refreshForUpdate, and Collection::fresh) skip global scopes.
 * Ownership is checked before reloading, so another contract's data is never loaded, and again after.
 */
trait ChecksContractOnReload
{
    /**
     * @param  array<int, string>|string  $with
     */
    public function fresh($with = []): ?static
    {
        $this->assertInCurrentContract();
        $fresh = parent::fresh($with);
        $fresh?->assertInCurrentContract();

        return $fresh;
    }

    public function refresh(): static
    {
        $this->assertInCurrentContract();
        parent::refresh();
        $this->assertInCurrentContract();

        return $this;
    }

    public function refreshForUpdate(): static
    {
        $this->assertInCurrentContract();
        parent::refreshForUpdate();
        $this->assertInCurrentContract();

        return $this;
    }

    /**
     * @param  array<int, static>  $models
     * @return ContractCollection<int, static>
     */
    public function newCollection(array $models = []): ContractCollection
    {
        return new ContractCollection($models);
    }

    public function assertInCurrentContract(): void
    {
        $owner = $this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id');

        if ($owner === null || (int) $owner !== app(ContractContext::class)->id()) {
            throw new ContractMismatch;
        }
    }
}
