{{-- Help and contact footer for the contract. Plain text only; Blade escapes it. --}}
<footer class="sf-footer">
    @if ($brandHasHelp)
        {{-- The contract's own brand help (task 7) is shown above by the brand footer. --}}
    @elseif ($help === null)
        <div>Contact your Southern Uniforms account manager.</div>
    @else
        <div>
            <strong>Need help?</strong>
            @if ($help['email'] !== null) <a href="mailto:{{ str_replace('%40', '@', rawurlencode($help['email'])) }}">{{ $help['email'] }}</a>@endif
            @if ($help['phone'] !== null) {{ $help['email'] !== null ? ' · ' : '' }}<a href="tel:{{ preg_replace('/[^0-9+]/', '', $help['phone']) }}">{{ $help['phone'] }}</a>@endif
            @if ($help['hours'] !== null) · {{ $help['hours'] }}@endif
            @if ($help['note'] !== null)<br>{{ $help['note'] }}@endif
        </div>
    @endif
    <div><a href="{{ $termsUrl }}">Terms of use</a> · <a href="{{ $privacyUrl }}">Privacy notice</a></div>
</footer>
