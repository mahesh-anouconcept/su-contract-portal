<?php

namespace App\Audit;

use App\Models\Audit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use LogicException;

/**
 * The one place that writes an explicit (non-OwenIt) audit row: actor, subject, event, before and
 * after sets, and the request's safe URL, address and agent. Callers write their change and this
 * row in one transaction, so a failed audit rolls the change back.
 */
final class AuditRow
{
    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function write(Model $subject, string $event, ?Authenticatable $actor, array $old, array $new, ?int $contractId = null, ?int $actingStaffId = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Write the change and its audit row in one transaction.');
        }

        Audit::query()->create([
            'contract_id' => $contractId,
            'user_type' => $actor instanceof Model ? $actor->getMorphClass() : null,
            'user_id' => $actor?->getAuthIdentifier(),
            'event' => $event,
            'auditable_type' => $subject->getMorphClass(),
            'auditable_id' => $subject->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'url' => SafeUrlResolver::current(),
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent(),
            ...($actingStaffId === null ? [] : ['acting_staff_id' => $actingStaffId]),
        ]);
    }
}
