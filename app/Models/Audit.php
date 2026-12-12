<?php

namespace App\Models;

use App\Audit\AuditChain;
use App\Auth\ActingOnBehalf;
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
            // While a staff member acts for a person, the person is the actor and the staff member is named here (R7).
            $acting = $audit->getAttribute('acting_staff_id') ?? ActingOnBehalf::staffIdFor($audit->getAttribute('user_type'), $audit->getAttribute('user_id'));

            if ($acting !== null) {
                $audit->setAttribute('acting_staff_id', $acting);
            }
            RestoreAuditValues::apply($audit);
            app(AuditChain::class)->link($audit);
        });

        foreach (['updating', 'deleting'] as $event) {
            static::registerModelEvent($event, fn () => throw new LogicException('Audit rows are append-only.'));
        }
    }
}
