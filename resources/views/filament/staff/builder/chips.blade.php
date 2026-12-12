{{-- Part chips, Figma 15:777: one chip per part with its status; a click scrolls to the part's card. --}}
<nav class="flex flex-wrap gap-1.5" aria-label="Parts of the contract" data-test="builder-chips"
    @if ($scrollTo) x-data x-init="$nextTick(() => document.getElementById('part-{{ $scrollTo }}')?.scrollIntoView({ behavior: 'smooth' }))" @else x-data @endif>
    @foreach ($chips as $chip)
        <button type="button" x-on:click="document.getElementById('part-{{ $chip['part'] }}')?.scrollIntoView({ behavior: 'smooth', block: 'start' })"
            class="flex h-7 items-center gap-1.5 rounded-full border border-[#e4e7ec] bg-white px-2.5 text-xs font-medium leading-4 text-[#0e1726] hover:border-[#d0d5dd]">
            @if ($chip['status'] === 'done')
                <x-filament::icon icon="heroicon-m-check-circle" class="size-3.5 text-[#2e9e57]" />
            @elseif ($chip['status'] === 'warning')
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-3.5 text-[#d9930d]" />
            @else
                <span class="size-3 rounded-full border border-[#98a2b3]"></span>
            @endif
            {{ $chip['label'] }}
        </button>
    @endforeach
</nav>
