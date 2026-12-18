{{-- Under the open Details step: "Step N of M" and Save and continue (or Next for someone who may only look). --}}
@php($next = $steps[$current + 1] ?? null)
<div class="cbd-pager">
    <span>Step {{ $current + 1 }} of {{ count($steps) }}</span>
    @if ($canEdit)
        <button type="button" class="cbd-go" wire:click="saveStep" wire:loading.attr="disabled" wire:target="saveStep">{{ $next ? 'Save and continue' : 'Save' }}</button>
    @elseif ($next && $next['url'])
        <a class="cbd-go" href="{{ $next['url'] }}">Next</a>
    @endif
</div>
