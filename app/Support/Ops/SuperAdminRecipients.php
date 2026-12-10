<?php

namespace App\Support\Ops;

use App\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Lunar\Admin\Models\Staff;

/**
 * Who receives operations alerts: every active super admin. If none exists yet (a fresh install),
 * the OPS_ALERT_EMAIL fallback receives them, so an alert never goes nowhere.
 */
final class SuperAdminRecipients
{
    /** @return list<string> */
    public static function emails(): array
    {
        $emails = Staff::query()
            ->whereNotNull('activated_at')
            ->whereNull('deactivated_at')
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', Role::SUPER_ADMIN)->where('guard_name', Role::GUARD))
            ->pluck('email')
            ->filter()
            ->values()
            ->all();

        if ($emails === []) {
            $fallback = config('ops.alert_fallback_email');
            $emails = is_string($fallback) && $fallback !== '' ? [$fallback] : [];
        }

        return array_values(array_unique($emails));
    }
}
