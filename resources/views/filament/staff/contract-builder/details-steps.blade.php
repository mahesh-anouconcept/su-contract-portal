{{-- The step list: the Details stages and, on a draft, Main admin and sites and Products and prices. Each step is its own address. --}}
<nav aria-label="Contract steps" style="position:sticky;top:76px;background:#fff;border:1px solid #eaeaef;border-radius:10px;padding:6px">
    <ol style="list-style:none;margin:0;padding:0;display:grid;gap:2px">
        @foreach ($steps as $index => $item)
            @php($on = $index === $current)
            <li>
                <a @if ($item['url']) href="{{ $item['url'] }}" @endif @if ($on) aria-current="step" @endif
                   style="display:flex;align-items:center;gap:10px;padding:9px 10px;border-radius:6px;text-decoration:none;font-size:14px;border-left:3px solid {{ $on ? '#4b48a0' : 'transparent' }};{{ $on ? 'background:#f4f4fb;color:#32324d;font-weight:600' : 'color:#32324d' }}">
                    <span style="flex:1">{{ $item['label'] }}@if (! $item['done'] && ($item['reasons'] ?? []) !== [])<span data-test="step-reason" style="display:block;margin-top:2px;font-size:12px;font-weight:400;color:#8e8ea9">{{ implode('. ', $item['reasons']) }}</span>@endif</span>
                    <x-filament::badge size="sm" :color="$item['done'] ? 'success' : 'gray'">{{ $item['done'] ? 'Done' : 'To do' }}</x-filament::badge>
                </a>
            </li>
        @endforeach
    </ol>
</nav>
