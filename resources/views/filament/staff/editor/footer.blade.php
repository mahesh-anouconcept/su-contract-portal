{{-- Back and Next, Figma B-01. --}}
<div class="mt-4 flex items-center gap-4 rounded-xl border border-[#e4e7ec] bg-white px-5 py-3.5 shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="editor-footer">
    @if ($previous)
        <x-filament::button type="button" color="gray" outlined icon="heroicon-m-arrow-left" wire:click="goTo('{{ $previous }}')" data-test="back">Back: {{ $previousLabel }}</x-filament::button>
    @else
        <x-filament::button type="button" color="gray" outlined icon="heroicon-m-arrow-left" disabled data-test="back">Back</x-filament::button>
    @endif
    <p class="min-w-0 flex-1 text-[13px] leading-[18px] text-[#475467]">You can leave at any time. The draft is kept and reopens at this group.</p>
    @if ($next)
        <x-filament::button type="button" icon="heroicon-m-arrow-right" wire:click="goTo('{{ $next }}')" data-test="next">Next: {{ $nextLabel }}</x-filament::button>
    @endif
</div>
