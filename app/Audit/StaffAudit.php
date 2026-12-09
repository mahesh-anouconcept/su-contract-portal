<?php

namespace App\Audit;

use App\Models\Audit;
use App\Models\Role;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use LogicException;
use Lunar\Admin\Models\Staff;

/**
 * Explicit audit rows for writes to Lunar's Staff model, which is not ours and has no OwenIt
 * auditing, and for staff role changes (role and permission sets live in pivot tables, which fire
 * no model events). Values are named by the caller and never include secrets. The caller writes
 * the change and this row in one transaction, so a failed audit rolls the change back.
 */
final class StaffAudit
{
    /** Attributes that may appear in a staff audit row. Secrets never do. */
    private const SAFE_ATTRIBUTES = ['email', 'first_name', 'last_name', 'activated_at', 'deactivated_at', 'roles', 'permissions', 'holders', 'name'];

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function record(Staff|Role $subject, string $event, ?Authenticatable $actor, array $old = [], array $new = []): void
    {
        $unsafe = array_diff(array_keys($old + $new), self::SAFE_ATTRIBUTES);
        if ($unsafe !== []) {
            throw new LogicException('Staff audit rows cannot hold '.implode(', ', $unsafe).'.');
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Write the staff change and its audit row in one transaction.');
        }

        Audit::query()->create([
            'contract_id' => null,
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
        ]);
    }
}
