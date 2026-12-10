<?php

namespace App\Filament;

use App\Allowances\AllowanceRefused;
use App\Auth\ClientAccessRefused;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\ContractEngine\ContractRulesRefused;
use App\Exceptions\ContractMismatch;
use App\Exceptions\StaleRecord;
use App\Lunar\Cart\CartRefused;
use App\Orders\OrderRefused;
use App\Restore\RestoreRefused;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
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
        $refusal = self::refusal($change);

        if ($refusal !== null) {
            Notification::make()->danger()->title('Not changed')->body($refusal)->persistent()->send();

            return false;
        }

        Notification::make()->success()->title($success)->send();

        return true;
    }

    /**
     * Runs a change inside a Filament form page's save (create or edit). If a rule refuses it, the
     * reason is shown and saving stops (Halt); otherwise the change's result is returned.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function saving(Closure $change, string $title): mixed
    {
        $result = null;
        $refusal = self::refusal(function () use ($change, &$result): void {
            $result = $change();
        });

        if ($refusal !== null) {
            Notification::make()->danger()->title($title)->body($refusal)->persistent()->send();

            throw new Halt;
        }

        return $result;
    }

    /** The plain-language reason a rule refused the change, or null if it went through. */
    private static function refusal(Closure $change): ?string
    {
        try {
            $change();
        } catch (ValidationException $invalid) {
            return (string) collect($invalid->errors())->flatten()->first();
        } catch (StaffRoleRefused|ClientAccessRefused|ContractRulesRefused|AllowanceRefused|OrderRefused|CartRefused|RestoreRefused|AuthorizationException|ContractMismatch|StaleRecord $refused) {
            return $refused->getMessage();
        }

        return null;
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
    public static function confirmCode(string $action, int|string $target, #[SensitiveParameter] ?string $code, string $guard = StaffRoles::GUARD): bool
    {
        if (filled($code) && app(StepUp::class)->confirm($guard, $action, $target, (string) $code)) {
            return true;
        }

        Notification::make()->danger()->title('Code not accepted')
            ->body('Enter the current 6-digit code from your authenticator app. Each code works only once.')
            ->persistent()->send();

        return false;
    }
}
