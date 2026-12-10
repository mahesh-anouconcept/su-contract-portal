<?php

namespace App\Filament;

use App\Allowances\AllowanceRefused;
use App\Auth\ClientAccessRefused;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\ContractEngine\ContractRulesRefused;
use App\Lunar\Cart\CartRefused;
use App\Orders\OrderRefused;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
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
        } catch (StaffRoleRefused|ClientAccessRefused|ContractRulesRefused|AllowanceRefused|OrderRefused|CartRefused|AuthorizationException|ValidationException $refused) {
            $reason = $refused instanceof ValidationException ? $refused->validator->errors()->first() : $refused->getMessage();
            Notification::make()->danger()->title('Not changed')->body($reason)->persistent()->send();

            return false;
        }

        Notification::make()->success()->title($success)->send();

        return true;
    }

    /** The fresh one-time code asked for by serious actions. */
    public static function codeField(Closure $visible): TextInput
    {
        return TextInput::make('code')
            ->label('Code from your authenticator app')
            ->helperText('This is a serious change, so we ask for a fresh 6-digit code.')
            ->visible($visible)
            ->required($visible)
            ->autocomplete('one-time-code')
            ->inputMode('numeric')
            ->length(6);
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
