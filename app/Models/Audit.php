<?php

namespace App\Models;

use App\Audit\AuditChain;
use App\Models\Concerns\ChecksContractOnReload;
use App\Models\Contracts\ContractOwned;
use App\Models\Scopes\ContractScope;
use App\Restore\RestoreAuditValues;
use LogicException;
use OwenIt\Auditing\Models\Audit as BaseAudit;

/**
 * Audit rows: read only within the current contract, chained on insert, never changed.
 * The database also refuses UPDATE, DELETE and TRUNCATE (triggers and role grants).
 */
class Audit extends BaseAudit implements ContractOwned
{
    use ChecksContractOnReload;

    protected static function booted(): void
    {
        static::addGlobalScope(new ContractScope);

        static::creating(function (Audit $audit): void {
            RestoreAuditValues::apply($audit);
            app(AuditChain::class)->link($audit);
        });

        foreach (['updating', 'deleting'] as $event) {
            static::registerModelEvent($event, fn () => throw new LogicException('Audit rows are append-only.'));
        }
    }
}
