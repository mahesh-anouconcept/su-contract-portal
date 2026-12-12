<?php

namespace App\Filament\Auth;

use App\Auth\PanelAccess;
use App\Notifications\PasswordReset;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as FilamentRequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Timebox;
use SensitiveParameter;

/**
 * Filament's "forgot password" page, changed so the page reveals nothing: known, unknown, pending
 * and ineligible accounts all get the same message after the same time. A link is only sent to
 * someone PanelAccess would let in.
 */
class RequestPasswordReset extends FilamentRequestPasswordReset
{
    /** Figma 26:526. The link lifetime is the broker's, the same value that signs the emailed link. */
    public function getHeading(): string|Htmlable
    {
        return 'Reset your password';
    }

    /** Figma 26:526 calls the field "Work email", as the sign-in does. */
    protected function getEmailFormComponent(): Component
    {
        $field = parent::getEmailFormComponent();

        return $field instanceof TextInput ? $field->label('Work email') : $field;
    }

    protected function getRequestFormAction(): Action
    {
        return parent::getRequestFormAction()->label('Send reset link');
    }

    public function getSubheading(): string|Htmlable|null
    {
        $minutes = (int) config('auth.passwords.'.Filament::getAuthPasswordBroker().'.expire', 60);

        return 'Enter your work email. If it matches an account, we will send a reset link. The link works for '.$minutes.' minutes and only once.';
    }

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
                $broker->sendResetLink($credentials, function (CanResetPassword $user, #[SensitiveParameter] string $token) use ($panel): void {
                    // Queued encrypted (PasswordReset), so the token never sits readable in the jobs table.
                    if (method_exists($user, 'notify')) {
                        $user->notify(new PasswordReset($this->resetUrl($panel, $token, $user)));
                    }
                });
            } catch (UniqueConstraintViolationException) {
                // A concurrent request created the token first.
            }
        }, (int) config('auth.timebox_duration', 200_000));

        $this->getSentNotification(Password::RESET_LINK_SENT)?->send();

        $this->form->fill();
    }

    /** A signed link that expires with the broker's token (Filament's own link never expires, and emails must). */
    private function resetUrl(Panel $panel, #[SensitiveParameter] string $token, CanResetPassword $user): string
    {
        $minutes = (int) config('auth.passwords.'.Filament::getAuthPasswordBroker().'.expire', 60);

        return URL::temporarySignedRoute(
            $panel->generateRouteName('auth.password-reset.reset'),
            now()->addMinutes($minutes),
            ['email' => $user->getEmailForPasswordReset(), 'token' => $token],
        );
    }
}
