@php($client = $client ?? false)
@extends('invitations.layout', ['heading' => $client ? 'Set up your account' : 'Set your password', 'subheading' => $client ? null : 'At least 12 characters. Next you sign in and set up an authenticator app.'])

@section('title', $client ? 'Set up your account' : 'Set your password')
@section('eyebrow', $client ? 'You’re invited' : 'You are invited')

@section('content')
    @if ($client && isset($inviter))
        <div class="su-inviter" data-test="invite-inviter">
            <span class="su-inviter-badge" aria-hidden="true">{{ $inviter['initials'] }}</span>
            <p>{{ $inviter['text'] }}</p>
        </div>
    @endif

    <form method="POST" action="{{ request()->fullUrl() }}" class="su-form">
        @csrf

        @if ($client && isset($email))
            <div class="fi-fo-field su-field">
                <label for="work_email" class="fi-fo-field-label">
                    <span class="fi-fo-field-label-content">Work email</span>
                </label>
                <x-filament::input.wrapper :disabled="true">
                    <x-filament::input id="work_email" type="text" :value="$email" disabled />
                </x-filament::input.wrapper>
                <p class="su-hint">Set by your admin. Ask them to change it.</p>
            </div>
        @endif

        <div class="fi-fo-field su-field">
            <label for="password" class="fi-fo-field-label">
                <span class="fi-fo-field-label-content">{{ $client ? 'Create password' : 'New password' }}</span>
            </label>
            <x-filament::input.wrapper :valid="! $errors->has('password')">
                <x-filament::input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required />
            </x-filament::input.wrapper>
            @error('password')
                <p class="fi-fo-field-wrp-error-message">{{ $message }}</p>
            @enderror
            @if ($client)
                <p class="su-hint">At least 12 characters, not a known breached password.</p>
            @endif
        </div>

        @if ($client)
            @include('filament.auth.password-strength')
        @endif

        <div class="fi-fo-field su-field">
            <label for="password_confirmation" class="fi-fo-field-label">
                <span class="fi-fo-field-label-content">Confirm the password</span>
            </label>
            <x-filament::input.wrapper>
                <x-filament::input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required />
            </x-filament::input.wrapper>
        </div>

        @if ($client)
            <div class="su-terms">
                <details class="su-legal" data-test="invite-terms-text">
                    <summary>Read the portal terms</summary>
                    <div class="sf-prose">
                        @include('filament.client.terms-text', ['privacyUrl' => null])
                        <p class="sf-muted" data-test="invite-terms-version">Version {{ $termsVersion }}</p>
                    </div>
                </details>
                <details class="su-legal" data-test="invite-privacy-text">
                    <summary>Read the privacy notice</summary>
                    <div class="sf-prose">@include('filament.client.privacy-text')</div>
                </details>
                <input type="hidden" name="terms_version" value="{{ $termsVersion }}">
                <label class="su-terms-row">
                    <input type="checkbox" name="terms" value="1" required class="fi-checkbox-input" data-test="invite-terms" @checked(old('terms'))>
                    <span>I agree to the portal terms and privacy notice</span>
                </label>
                @error('terms')
                    <p class="fi-fo-field-wrp-error-message">{{ $message }}</p>
                @enderror
            </div>
        @endif

        <x-filament::button type="submit" :loading-indicator="false" class="fi-full-width" style="width: 100%">
            {{ $client ? 'Create account' : 'Set password' }}
        </x-filament::button>
    </form>

    <div class="su-auth-callout" data-test="invite-callout">
        <x-filament::icon icon="heroicon-o-clock" class="su-auth-callout-icon" aria-hidden="true" />
        <p>This invite expires on {{ $expiresAt->copy()->timezone('Australia/Sydney')->format('d/m/Y') }}. Next, you sign in and set up your authenticator app.</p>
    </div>
@endsection
