<div class="su-auth-callout" data-test="auth-reset-note">
    <x-filament::icon icon="heroicon-o-shield-check" class="su-auth-callout-icon" aria-hidden="true" />
    <p>We show the same message whether or not the email has an account, so nobody can check who works here.</p>
</div>
<a href="{{ filament()->getLoginUrl() }}" class="su-auth-back" data-test="auth-back"><x-filament::icon icon="heroicon-m-arrow-left" aria-hidden="true" />Back to sign in</a>
