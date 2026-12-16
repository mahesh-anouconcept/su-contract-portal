{{-- The Details steps: one per stage, with a tick when nothing is missing. Each step is its own address. --}}
<nav aria-label="Contract details steps" style="position:sticky;top:76px;background:#fff;border:1px solid #eaeaef;border-radius:10px;padding:8px">
    <ol style="list-style:none;margin:0;padding:0;display:grid;gap:2px">
        @foreach ($steps as $index => $item)
            @php($on = $index === $current)
            <li>
                <a href="{{ $item['url'] }}" @if ($on) aria-current="step" @endif
                   style="display:flex;align-items:center;gap:10px;padding:9px 10px;border-radius:7px;text-decoration:none;font-size:14px;{{ $on ? 'background:#eeeef8;color:#4b48a0;font-weight:600' : 'color:#32324d' }}">
                    <span aria-hidden="true" style="width:22px;height:22px;border-radius:50%;display:grid;place-items:center;font-size:11px;font-weight:700;flex:none;{{ $item['done'] ? 'background:#328048;color:#fff' : 'border:1.5px dashed #a5a5ba;color:#666687' }}">@if ($item['done'])✓@else{{ $index + 1 }}@endif</span>
                    <span style="flex:1">{{ $item['label'] }}</span>
                    @unless ($item['done'])<span class="sr-only">(to do)</span>@endunless
                </a>
            </li>
        @endforeach
    </ol>
</nav>
