<?php

namespace App\Filament\Auth;

use App\Auth\ClientMembership;
use App\Auth\PanelAccess;
use App\Branding\ClientTheme;
use App\Branding\SignInBrand;
use App\Security\SecurityAlerts;
use App\Security\SecurityEvents;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as FilamentLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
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
            $this->auditFailure();

            throw $exception;
        }

        if ($response !== null) {
            RateLimiter::clear($key);
        }

        return $response;
    }

    /**
     * Audits the failure (ASVS 7.2.1): a wrong code when the one-time code step was showing, otherwise a
     * wrong password or an account that may not sign in. The 10th failure also writes the lockout and
     * alerts the super admins. Rows hold a hashed email, never a password or code.
     */
    private function auditFailure(): void
    {
        $guard = Filament::getAuthGuard();
        $email = (string) ($this->data['email'] ?? '');
        $key = $this->accountThrottleKey();

        SecurityEvents::record(filled($this->userUndertakingMultiFactorAuthentication) ? 'mfa_code_failed' : 'sign_in_failed', $guard, $email);

        if (RateLimiter::attempts($key) === self::ACCOUNT_MAX_FAILURES) {
            SecurityEvents::record('account_locked', $guard, $email);
            SecurityAlerts::raise(
                'lockout:'.$key,
                'Repeated failed sign-ins locked an account',
                ['Panel: '.$guard, 'The account was locked for 15 minutes after '.self::ACCOUNT_MAX_FAILURES.' failures.', 'See the activity log for the event.'],
            );
        }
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

    /**
     * Signed in, the sign-in page at the panel root sends the person on (Filament's default would
     * return them to the panel root, which is this page).
     */
    #[Unexposed]
    public function mount(): void
    {
        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getHomeUrl());
        }

        $this->form->fill();

        $contract = app(SignInBrand::class)->contract();

        if ($contract !== null) {
            app(ClientTheme::class)->apply($contract);
        }
    }

    /** Both sign-ins (Figma 26:8 and 27:205) call the email field "Work email". */
    protected function getEmailFormComponent(): Component
    {
        $field = parent::getEmailFormComponent();

        return $field instanceof TextInput ? $field->label('Work email') : $field;
    }

    /** The code step's button (Figma 26:49, 27:258): "Verify and continue" for staff, "Verify" for clients. */
    protected function getMultiFactorAuthenticateFormAction(): Action
    {
        return parent::getMultiFactorAuthenticateFormAction()->label($this->isStaffPanel() ? 'Verify and continue' : 'Verify');
    }

    private function isStaffPanel(): bool
    {
        return Filament::getCurrentOrDefaultPanel()->getId() === PanelAccess::STAFF_PANEL;
    }

    private function isAskingForCode(): bool
    {
        return filled($this->userUndertakingMultiFactorAuthentication);
    }

    /** The one-time code step (Figma 26:49, 27:258): a shield, then what to enter. */
    public function getHeading(): string|Htmlable
    {
        if (! $this->isAskingForCode()) {
            return parent::getHeading();
        }

        return new HtmlString('<span class="su-auth-icon">'.\Filament\Support\generate_icon_html(Heroicon::OutlinedShieldCheck)->toHtml().'</span>'.e('Enter your 6-digit code'));
    }

    /**
     * Staff: whose account to use (Figma 26:8). Client: the contract's name, which comes only from a
     * valid signed address (SignInBrand), never from what the visitor typed or the URL.
     */
    public function getSubheading(): string|Htmlable|null
    {
        $brand = app(SignInBrand::class)->brand();

        if ($this->isAskingForCode()) {
            $email = trim((string) ($this->data['email'] ?? ''));

            return $this->isStaffPanel()
                ? 'Open your authenticator app and enter the code for Southern Uniforms'.($email === '' ? '.' : ' ('.$email.').')
                : 'Open your authenticator app and enter the code for '.$brand->name.'.';
        }

        if ($this->isStaffPanel()) {
            return 'Use your Southern Uniforms work account.';
        }

        return $brand->isCustom ? 'Use your '.$brand->name.' work email.' : 'Use your work email.';
    }

    /**
     * Asked at the password, at the one-time code and again at the final sign-in. A person who came
     * through a contract's branded address signs in only if they are a member of that contract.
     */
    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        $panel = Filament::getCurrentOrDefaultPanel();

        if (! PanelAccess::allows($user, $panel)) {
            return false;
        }

        $through = $panel->getId() === PanelAccess::CLIENT_PANEL ? app(SignInBrand::class)->contract() : null;

        return $through === null || ClientMembership::openContractOf($user)?->is($through) === true;
    }

    private function accountThrottleKey(): string
    {
        $email = Str::lower(trim((string) ($this->data['email'] ?? '')));

        return 'sign-in:account:'.hash('sha256', Filament::getAuthGuard().'|'.$email);
    }
}
