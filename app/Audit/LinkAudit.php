<?php

namespace App\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Explicit audit rows for link writes: pivot rows (product to collection, variant to option value)
 * change without model events, so the caller writes the change and this row in one transaction,
 * naming the before and after sets. The actor is the staff member signed in on the staff guard.
 */
final class LinkAudit
{
    /**
     * @param  list<int>  $before
     * @param  list<int>  $after
     */
    public static function record(Model $subject, string $event, string $set, array $before, array $after): void
    {
        sort($before);
        sort($after);

        AuditRow::write($subject, $event, Auth::guard('staff')->user(), [$set => $before], [$set => $after]);
    }
}
