@extends('invitations.layout')

@section('title', 'Link expired')

@section('content')
    <h1>This link has expired</h1>
    <p>Invitation links last 72 hours. We can send a new link to the email address your invitation was sent to.</p>

    <form method="POST" action="{{ $resendUrl }}">
        @csrf
        <button type="submit">Send me a new link</button>
    </form>
@endsection
