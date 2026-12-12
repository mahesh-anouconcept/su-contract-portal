@extends('invitations.layout', ['heading' => 'This link is not valid', 'subheading' => 'It may already have been used or replaced by a newer link. Ask a Southern Uniforms administrator for a new invitation.'])

@section('title', 'Link not valid')
@section('icon')<x-filament::icon icon="heroicon-o-lock-closed" />@endsection
@section('content')
@endsection
