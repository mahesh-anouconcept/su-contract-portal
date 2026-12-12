@php($client = $client ?? false)
@extends('invitations.layout', [
    'heading' => $client ? 'This invite link has expired' : 'This link has expired',
    'iconTone' => 'warn',
    'subheading' => $client
        ? 'Invites last 72 hours for your security. You can ask for a new link below.'
        : 'Invitation links last 72 hours. We can send a new link to the email address your invitation was sent to.',
])

@section('title', 'Link expired')
@section('icon')<x-filament::icon icon="heroicon-o-clock" />@endsection

@section('content')
    <form method="POST" action="{{ $resendUrl }}" class="su-form">
        @csrf
        <x-filament::button type="submit" :loading-indicator="false" style="width: 100%">
            {{ $client ? 'Send me a new invite' : 'Send me a new link' }}
        </x-filament::button>
    </form>
    @if ($client)
        <p class="su-auth-note">The new link goes to the email address your invitation was sent to.</p>
    @endif
@endsection
