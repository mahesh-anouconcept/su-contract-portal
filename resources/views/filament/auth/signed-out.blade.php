@extends('invitations.layout', ['heading' => 'You were signed out', 'subheading' => 'For security, we sign you out after '.$idleMinutes.' minutes without activity.'])

@section('title', 'Signed out')
@section('icon')<x-filament::icon icon="heroicon-o-lock-closed" />@endsection

@section('content')
    <x-filament::button tag="a" :href="filament()->getLoginUrl()" :loading-indicator="false" style="width: 100%" data-test="signed-out-sign-in">
        Sign in again
    </x-filament::button>
@endsection
