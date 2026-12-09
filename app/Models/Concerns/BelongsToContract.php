<?php

namespace App\Models\Concerns;

use App\Exceptions\ContractMismatch;
use App\Models\Contract;
use App\Models\Scopes\ContractScope;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For every client-owned model: reads are limited to the current contract, new records join it,
 * and no record of another contract can be updated, deleted or reloaded.
 */
trait BelongsToContract
{
    use AuditedWrites;

    public static function bootBelongsToContract(): void
    {
        static::addGlobalScope(new ContractScope);

        static::creating(function (self $model): void {
            $current = app(ContractContext::class)->id();

            if ($model->getAttribute('contract_id') === null) {
                $model->setAttribute('contract_id', $current);
            } elseif ((int) $model->getAttribute('contract_id') !== $current) {
                throw new ContractMismatch;
            }
        });

        // Ownership is checked again on every write. "updating" also covers increment(),
        // which runs an unscoped query.
        foreach (['updating', 'deleting'] as $event) {
            static::registerModelEvent($event, function (self $model): void {
                if ($model->isDirty('contract_id')) {
                    throw new ContractMismatch;
                }

                $model->assertInCurrentContract();
            });
        }
    }

    /** @return BelongsTo<Contract, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * fresh(), refresh() and refreshForUpdate() reload without global scopes, so the result is checked.
     *
     * @param  array<int, string>|string  $with
     */
    public function fresh($with = []): ?static
    {
        $fresh = parent::fresh($with);
        $fresh?->assertInCurrentContract();

        return $fresh;
    }

    public function refresh(): static
    {
        parent::refresh();
        $this->assertInCurrentContract();

        return $this;
    }

    public function refreshForUpdate(): static
    {
        parent::refreshForUpdate();
        $this->assertInCurrentContract();

        return $this;
    }

    /** Runs first in every audited write, before the stale check, so a foreign record reads as foreign. */
    protected function guardWrite(): void
    {
        if ($this->isDirty('contract_id')) {
            throw new ContractMismatch;
        }

        $this->assertInCurrentContract();
    }

    public function assertInCurrentContract(): void
    {
        $owner = $this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id');

        if ((int) $owner !== app(ContractContext::class)->id()) {
            throw new ContractMismatch;
        }
    }
}
