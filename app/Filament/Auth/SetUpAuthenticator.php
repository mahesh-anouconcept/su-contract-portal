<?php

namespace App\Filament\Auth;

use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Filament's "set up two-factor authentication" page with the wording of Figma 26:86. Only the
 * text changes: scanning, the code check and the recovery codes stay Filament's own
 * (AuditedAppAuthentication), so nothing about how the secret is made or stored moves.
 */
class SetUpAuthenticator extends SetUpRequiredMultiFactorAuthentication
{
    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return new HtmlString('<span class="su-auth-eyebrow">'.e('Secure your account').'</span>'.e('Set up your authenticator app'));
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        return 'You need a code from this app every time you sign in. It protects client orders, prices and payments.';
    }
}
