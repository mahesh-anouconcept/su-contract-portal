{{-- Help and contact footer for the contract. Plain text only; Blade escapes it. --}}
<footer class="sf-footer">
    <div>
        <strong>Need help?</strong>
        @if ($help === null)
            Contact your Southern Uniforms account manager.
        @else
            @if ($help['email'] !== null) <a href="mailto:{{ $help['email'] }}">{{ $help['email'] }}</a>@endif
            @if ($help['phone'] !== null) {{ $help['email'] !== null ? ' · ' : '' }}<a href="tel:{{ preg_replace('/[^0-9+]/', '', $help['phone']) }}">{{ $help['phone'] }}</a>@endif
            @if ($help['hours'] !== null) · {{ $help['hours'] }}@endif
            @if ($help['note'] !== null)<br>{{ $help['note'] }}@endif
        @endif
    </div>
    <div><a href="{{ $termsUrl }}">Terms of use</a> · <a href="{{ $privacyUrl }}">Privacy notice</a></div>
</footer>
