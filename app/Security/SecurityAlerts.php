<?php

namespace App\Security;

use App\Models\Role;
use App\Notifications\SecurityAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;

/**
 * Queued email alerts to the active super admins (ASVS 7.1). Each key is sent at most once every
 * 15 minutes; repeats in between are counted and reported with the next alert. Lines hold ids,
 * counts and event names only, never secrets, emails or card data.
 */
final class SecurityAlerts
{
    public const WINDOW_SECONDS = 15 * 60;

    /**
     * @param  list<string>  $lines
     * @return bool true when an alert was queued, false when it was held back
     */
    public static function raise(string $key, string $subject, array $lines): bool
    {
        $gate = 'security-alert:'.hash('sha256', $key);

        if (! Cache::add($gate, 1, self::WINDOW_SECONDS)) {
            Cache::add($gate.':held', 0, self::WINDOW_SECONDS * 4);
            Cache::increment($gate.':held');

            return false;
        }

        $held = (int) Cache::pull($gate.':held');

        if ($held > 0) {
            $lines[] = "Held back since the last alert: {$held} repeat".($held === 1 ? '' : 's').'.';
        }

        $emails = self::superAdminEmails();

        if ($emails === []) {
            Log::critical("Security alert with no super admin to tell: {$subject}", ['lines' => $lines]);

            return false;
        }

        foreach ($emails as $email) {
            Notification::route('mail', $email)->notify(new SecurityAlert($subject, $lines));
        }

        return true;
    }

    /** @return list<string> */
    private static function superAdminEmails(): array
    {
        return Staff::query()
            ->whereNotNull('activated_at')
            ->whereNull('deactivated_at')
            ->whereHas('roles', fn (Builder $roles) => $roles->where('name', Role::SUPER_ADMIN)->where('guard_name', Role::GUARD))
            ->pluck('email')
            ->filter(fn (mixed $email): bool => is_string($email) && $email !== '')
            ->values()
            ->all();
    }
}
