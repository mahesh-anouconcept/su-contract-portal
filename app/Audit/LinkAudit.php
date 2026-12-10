<?php

namespace App\Audit;

use App\Models\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use LogicException;
use Lunar\Admin\Models\Staff;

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
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Write the link change and its audit row in one transaction.');
        }

        $actor = Auth::guard('staff')->user();
        sort($before);
        sort($after);

        Audit::query()->create([
            'contract_id' => null,
            'user_type' => $actor instanceof Staff ? $actor->getMorphClass() : null,
            'user_id' => $actor instanceof Staff ? $actor->getKey() : null,
            'event' => $event,
            'auditable_type' => $subject->getMorphClass(),
            'auditable_id' => $subject->getKey(),
            'old_values' => [$set => $before],
            'new_values' => [$set => $after],
            'url' => SafeUrlResolver::current(),
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);
    }
}
