@extends('invitations.layout', ['heading' => 'Set your password', 'subheading' => 'At least 12 characters. Next you sign in and set up an authenticator app.'])

@section('title', 'Set your password')
@section('eyebrow', 'You are invited')

@section('content')
    <form method="POST" action="{{ request()->fullUrl() }}" class="su-form">
        @csrf

        <div class="fi-fo-field su-field">
            <label for="password" class="fi-fo-field-label">
                <span class="fi-fo-field-label-content">New password</span>
            </label>
            <x-filament::input.wrapper :valid="! $errors->has('password')">
                <x-filament::input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required />
            </x-filament::input.wrapper>
            @error('password')
                <p class="fi-fo-field-wrp-error-message">{{ $message }}</p>
            @enderror
        </div>

        <div class="fi-fo-field su-field">
            <label for="password_confirmation" class="fi-fo-field-label">
                <span class="fi-fo-field-label-content">Confirm the password</span>
            </label>
            <x-filament::input.wrapper>
                <x-filament::input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required />
            </x-filament::input.wrapper>
        </div>

        <x-filament::button type="submit" :loading-indicator="false" class="fi-full-width" style="width: 100%">
            Set password
        </x-filament::button>
    </form>

    <div class="su-auth-callout" data-test="invite-callout">
        <x-filament::icon icon="heroicon-o-clock" class="su-auth-callout-icon" aria-hidden="true" />
        <p>This invite expires on {{ $expiresAt->copy()->timezone('Australia/Sydney')->format('d/m/Y') }}. Next, you sign in and set up your authenticator app.</p>
    </div>
@endsection
