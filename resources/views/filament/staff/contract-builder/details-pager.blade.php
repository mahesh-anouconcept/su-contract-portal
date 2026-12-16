{{-- Back and Next under the open Details step. Each card is saved with its own Save button. --}}
@php($previous = $steps[$current - 1] ?? null)
@php($next = $steps[$current + 1] ?? null)
<div style="display:flex;align-items:center;gap:12px;margin-top:16px">
    @if ($previous)
        <x-filament::button tag="a" :href="$previous['url']" color="gray" icon="heroicon-m-arrow-left">Back: {{ $previous['label'] }}</x-filament::button>
    @endif
    <span style="margin-left:auto;color:#8e8ea9;font-size:13px">Step {{ $current + 1 }} of {{ count($steps) }}</span>
    @if ($next)
        <x-filament::button tag="a" :href="$next['url']" icon="heroicon-m-arrow-right" icon-position="after">Next: {{ $next['label'] }}</x-filament::button>
    @endif
</div>
