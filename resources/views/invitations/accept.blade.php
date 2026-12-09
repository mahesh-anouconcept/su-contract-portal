@extends('invitations.layout')

@section('title', 'Set your password')

@section('content')
    <h1>Set your password</h1>
    <p>Choose a password of at least 12 characters. After this you sign in and set up an authenticator app.</p>

    <form method="POST" action="{{ request()->fullUrl() }}">
        @csrf
        <label for="password">New password</label>
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required>
        @error('password')
            <p class="error">{{ $message }}</p>
        @enderror

        <label for="password_confirmation">Confirm the password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required>

        <button type="submit">Set password</button>
    </form>
@endsection
