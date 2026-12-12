@extends('invitations.layout', ['heading' => 'This link has expired', 'iconTone' => 'warn', 'subheading' => 'Invitation links last 72 hours. We can send a new link to the email address your invitation was sent to.'])

@section('title', 'Link expired')
@section('icon')<x-filament::icon icon="heroicon-o-clock" />@endsection

@section('content')
    <form method="POST" action="{{ $resendUrl }}" class="su-form">
        @csrf
        <x-filament::button type="submit" :loading-indicator="false" style="width: 100%">
            Send me a new link
        </x-filament::button>
    </form>
@endsection
