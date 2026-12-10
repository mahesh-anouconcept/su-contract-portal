<?php

namespace App\Filament\Auth;

use App\Auth\PanelAccess;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Filament's sign-in page with three changes:
 * - panel access comes from PanelAccess (Lunar lets every staff record in);
 * - an account lock of 10 failures per 15 minutes per guard and email, whatever the address,
 *   on top of Filament's limit of 5 attempts a minute per address;
 * - no "remember me".
 */
class Login extends FilamentLogin
{
    public const ACCOUNT_MAX_FAILURES = 10;

    public const ACCOUNT_DECAY_SECONDS = 15 * 60;

    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        $key = $this->accountThrottleKey();

        if (RateLimiter::tooManyAttempts($key, self::ACCOUNT_MAX_FAILURES)) {
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class,
                'authenticate',
                (string) request()->ip(),
                RateLimiter::availableIn($key),
            ))?->send();

            return null;
        }

        try {
            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            RateLimiter::hit($key, self::ACCOUNT_DECAY_SECONDS);

            throw $exception;
        }

        if ($response !== null) {
            RateLimiter::clear($key);
        }

        return $response;
    }

    /** No "remember me": a long-lived cookie would skip both the password and the app code. */
    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        return PanelAccess::allows($user, Filament::getCurrentOrDefaultPanel());
    }

    private function accountThrottleKey(): string
    {
        $email = Str::lower(trim((string) ($this->data['email'] ?? '')));

        return 'sign-in:account:'.hash('sha256', Filament::getAuthGuard().'|'.$email);
    }
}
