<?php

namespace App\Audit;

use App\Models\Role;
use Illuminate\Contracts\Auth\Authenticatable;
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
    private const SAFE_ATTRIBUTES = ['email', 'first_name', 'last_name', 'activated_at', 'deactivated_at', 'roles', 'permissions', 'holders', 'name', 'contracts_limited', 'contracts'];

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

        AuditRow::write($subject, $event, $actor, $old, $new);
    }
}
