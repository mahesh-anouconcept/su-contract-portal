<?php

namespace App\Filament\Auth;

use App\Audit\StaffAudit;
use App\Auth\PanelAccess;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\PasswordResetResponse;
use Filament\Auth\Pages\PasswordReset\ResetPassword as FilamentResetPassword;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use LogicException;
use Lunar\Admin\Models\Staff;

/**
 * Filament's "set a new password" page, changed in two ways:
 * - only someone PanelAccess would let in can reset (pending staff cannot);
 * - the new password, the used token and the audit row commit together, or not at all.
 */
class ResetPassword extends FilamentResetPassword
{
    /** Figma 26:560. The address is the one in the signed link, shown escaped. */
    public function getHeading(): string|Htmlable
    {
        return 'Choose a new password';
    }

    /** Figma 26:560: the new password, a strength hint (browser only), then the confirmation. The email is the signed link's, shown above. */
    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            View::make('filament.auth.password-strength'),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    protected function getPasswordFormComponent(): Component
    {
        $field = parent::getPasswordFormComponent();

        return $field instanceof TextInput ? $field->label('New password') : $field;
    }

    protected function getPasswordConfirmationFormComponent(): Component
    {
        $field = parent::getPasswordConfirmationFormComponent();

        return $field instanceof TextInput ? $field->label('Confirm new password') : $field;
    }

    #[Unexposed]
    public function getResetPasswordFormAction(): Action
    {
        return parent::getResetPasswordFormAction()->label('Save and sign in');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return filled($this->email) ? 'For '.$this->email : null;
    }

    #[Exposed]
    public function resetPassword(): ?PasswordResetResponse
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return null;
        }

        if ($this->isResetPasswordRateLimited($this->email)) {
            return null;
        }

        $data = $this->form->getState();
        $data['email'] = $this->email;
        $data['token'] = $this->token;

        $panel = Filament::getCurrentOrDefaultPanel();
        $isEligible = true;

        // A closure, not an arrow function: the callback below must set $isEligible by reference.
        $status = DB::transaction(function () use ($data, $panel, &$isEligible): string {
            return Password::broker(Filament::getAuthPasswordBroker())->reset(
                $this->getCredentialsFromFormData($data),
                function (CanResetPassword $user) use ($data, $panel, &$isEligible): void {
                    if (! $user instanceof Model || ! $user instanceof Authenticatable) {
                        throw new LogicException('Password reset needs an Eloquent user.');
                    }

                    if (! PanelAccess::allows($user, $panel)) {
                        $isEligible = false;

                        return;
                    }

                    $user->forceFill([
                        $user->getAuthPasswordName() => Hash::make($data['password']),
                        $user->getRememberTokenName() => null, // remember-me is off; logout then writes nothing
                    ])->save();

                    if ($user instanceof Staff) {
                        StaffAudit::record($user, 'password_reset', $user);
                    }

                    event(new PasswordReset($user));
                },
            );
        });

        if ($isEligible && $status === Password::PASSWORD_RESET) {
            Notification::make()->title(__($status))->success()->send();

            return app(PasswordResetResponse::class);
        }

        // One message for a bad token, an unknown email and an ineligible account.
        Notification::make()->title(__(Password::INVALID_TOKEN))->danger()->send();

        return null;
    }
}
