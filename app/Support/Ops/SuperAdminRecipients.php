<?php

namespace App\Support\Ops;

use App\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * Who receives operations alerts: every active super admin. If none exists yet (a fresh install),
 * the OPS_ALERT_EMAIL fallback receives them (also when the database is down), so an alert never goes nowhere.
 */
final class SuperAdminRecipients
{
    /** @return list<string> */
    public static function emails(): array
    {
        // An alert about a database outage must still go out, so a failed lookup falls back to OPS_ALERT_EMAIL.
        try {
            $emails = Staff::query()
                ->whereNotNull('activated_at')
                ->whereNull('deactivated_at')
                ->whereHas('roles', fn (Builder $roles) => $roles->where('name', Role::SUPER_ADMIN)->where('guard_name', Role::GUARD))
                ->pluck('email')
                ->filter()
                ->values()
                ->all();
        } catch (Throwable) {
            $emails = [];
        }

        if ($emails === []) {
            $fallback = config('ops.alert_fallback_email');
            $emails = is_string($fallback) && $fallback !== '' ? [$fallback] : [];
        }

        return array_values(array_unique($emails));
    }
}
