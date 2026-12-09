<?php

namespace App\Filament\Auth;

use App\Auth\PanelAccess;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as FilamentRequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use SensitiveParameter;

/**
 * Filament's "forgot password" page, changed so the page reveals nothing: known, unknown, pending
 * and ineligible accounts all get the same message after the same time. A link is only sent to
 * someone PanelAccess would let in.
 */
class RequestPasswordReset extends FilamentRequestPasswordReset
{
    #[Exposed]
    public function request(): void
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $credentials = $this->getCredentialsFromFormData($this->form->getState());

        app(Timebox::class)->call(function () use ($credentials): void {
            $broker = Password::broker(Filament::getAuthPasswordBroker());
            $panel = Filament::getCurrentOrDefaultPanel();
            $user = $broker instanceof PasswordBroker ? $broker->getUser($credentials) : null;

            if (! $user instanceof Authenticatable || ! PanelAccess::allows($user, $panel)) {
                return;
            }

            try {
                // The broker's own per-account throttle may refuse; the response stays the same.
                $broker->sendResetLink($credentials, function (CanResetPassword $user, #[SensitiveParameter] string $token): void {
                    $notification = app(ResetPasswordNotification::class, ['token' => $token]);
                    $notification->url = Filament::getResetPasswordUrl($token, $user);

                    // Sent now, never queued: the reset token must not sit in the jobs table.
                    if (method_exists($user, 'notifyNow')) {
                        $user->notifyNow($notification);
                    }
                });
            } catch (UniqueConstraintViolationException) {
                // A concurrent request created the token first.
            }
        }, (int) config('auth.timebox_duration', 200_000));

        $this->getSentNotification(Password::RESET_LINK_SENT)?->send();

        $this->form->fill();
    }
}
