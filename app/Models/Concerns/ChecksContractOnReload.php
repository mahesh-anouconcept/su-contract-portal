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
        $this->assertReloadable();
        $fresh = parent::fresh($with);
        $fresh?->assertInCurrentContract();

        return $fresh;
    }

    public function refresh(): static
    {
        $this->assertReloadable();
        parent::refresh();
        $this->assertInCurrentContract();

        return $this;
    }

    public function refreshForUpdate(): static
    {
        $this->assertReloadable();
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

    /**
     * Reloads look the row up by the current key, so an unsaved key change could fetch another
     * contract's row: refused, as is a record of another contract.
     */
    public function assertReloadable(): void
    {
        if ($this->isDirty($this->getKeyName())) {
            throw new ContractMismatch('Save or discard the key change before reloading.');
        }

        $this->assertInCurrentContract();
    }

    public function assertInCurrentContract(): void
    {
        $owner = $this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id');

        if ($owner === null || (int) $owner !== app(ContractContext::class)->id()) {
            throw new ContractMismatch;
        }
    }
}
