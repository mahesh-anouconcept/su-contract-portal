<?php

namespace App\Filament\Staff;

use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use SensitiveParameter;

/**
 * Runs a staff screen's change and tells the person how it went with a Filament notification:
 * success, or the rule's own plain-language reason for refusing.
 */
final class Outcome
{
    public static function run(Closure $change, string $success): bool
    {
        try {
            $change();
        } catch (StaffRoleRefused|AuthorizationException $refused) {
            Notification::make()->danger()->title('Not changed')->body($refused->getMessage())->persistent()->send();

            return false;
        }

        Notification::make()->success()->title($success)->send();

        return true;
    }

    /**
     * Checks a one-time code for a step-up action. False (with a notification) if it is wrong.
     */
    public static function confirmCode(string $action, int $target, #[SensitiveParameter] ?string $code): bool
    {
        if (filled($code) && app(StepUp::class)->confirm(StaffRoles::GUARD, $action, $target, (string) $code)) {
            return true;
        }

        Notification::make()->danger()->title('Code not accepted')
            ->body('Enter the current 6-digit code from your authenticator app. Each code works only once.')
            ->persistent()->send();

        return false;
    }
}
