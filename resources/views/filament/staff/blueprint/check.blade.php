{{-- "Before it can go live": what the publish check still lists, in plain words. --}}
<div style="font-size:14px;line-height:1.5">
    @if ($missing === [] && $blockers === [] && $drift === [])
        <p style="color:#067647;font-weight:600">Nothing is missing. The contract can go live.</p>
    @else
        <ul style="margin:0;padding-left:18px">
            @foreach ($missing as $part)
                <li><strong>{{ $part['label'] }}</strong>: {{ implode(' ', $part['reasons']) }}</li>
            @endforeach
            @foreach ($blockers as $reason)
                <li>{{ $reason }}</li>
            @endforeach
            @foreach ($drift as $reason)
                <li>{{ $reason }}</li>
            @endforeach
        </ul>
    @endif
</div>
