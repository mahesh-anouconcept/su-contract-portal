<?php

namespace App\Models\Concerns;

use App\Exceptions\ContractMismatch;
use App\Models\Contract;
use App\Models\Scopes\ContractScope;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For every client-owned model (which must also implement ContractOwned): reads are limited to
 * the current contract, new records join it, and no record of another contract can be written
 * or reloaded.
 */
trait BelongsToContract
{
    use AuditedWrites;
    use ChecksContractOnReload;

    public static function bootBelongsToContract(): void
    {
        static::addGlobalScope(new ContractScope);

        // A second line of defence for paths that fire events without going through save(),
        // such as increment(), which runs an unscoped query.
        foreach (['updating', 'deleting'] as $event) {
            static::registerModelEvent($event, fn (self $model) => $model->guardWrite());
        }
    }

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /** New records join the current contract; a different contract is refused. */
    protected function guardCreate(): void
    {
        $current = app(ContractContext::class)->id();
        $given = $this->getAttribute('contract_id');

        if ($given !== null && (int) $given !== $current) {
            throw new ContractMismatch;
        }

        $this->setAttribute('contract_id', $current);
    }

    /** Runs first in every write to an existing record, before the stale check. */
    protected function guardWrite(): void
    {
        if ($this->isDirty('contract_id')) {
            throw new ContractMismatch;
        }

        $this->assertInCurrentContract();
    }
}
