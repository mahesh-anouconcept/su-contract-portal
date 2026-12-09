<?php

namespace App\Models;

use App\Audit\AuditChain;
use App\Models\Scopes\ContractScope;
use LogicException;
use OwenIt\Auditing\Models\Audit as BaseAudit;

/**
 * Audit rows: read only within the current contract, chained on insert, never changed.
 * The database also refuses UPDATE, DELETE and TRUNCATE (triggers and role grants).
 */
class Audit extends BaseAudit
{
    protected static function booted(): void
    {
        static::addGlobalScope(new ContractScope);

        static::creating(fn (Audit $audit) => app(AuditChain::class)->link($audit));

        foreach (['updating', 'deleting'] as $event) {
            static::registerModelEvent($event, fn () => throw new LogicException('Audit rows are append-only.'));
        }
    }
}
