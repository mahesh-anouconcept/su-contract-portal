{{-- Under the open Details step: Back, and Save and continue (or Next for someone who may only look). --}}
@php($previous = $steps[$current - 1] ?? null)
@php($next = $steps[$current + 1] ?? null)
<div style="display:flex;align-items:center;gap:12px;margin-top:16px">
    @if ($previous && $previous['url'])
        <x-filament::button tag="a" :href="$previous['url']" color="gray" icon="heroicon-m-arrow-left">Back</x-filament::button>
    @endif
    <span style="margin-left:auto;color:#8e8ea9;font-size:13px">Step {{ $current + 1 }} of {{ count($steps) }}</span>
    @if ($canEdit)
        <x-filament::button wire:click="saveStep" wire:loading.attr="disabled" wire:target="saveStep">{{ $next ? 'Save and continue' : 'Save' }}</x-filament::button>
    @elseif ($next && $next['url'])
        <x-filament::button tag="a" :href="$next['url']" icon="heroicon-m-arrow-right" icon-position="after">Next</x-filament::button>
    @endif
</div>
